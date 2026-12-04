import Fastify from "fastify";
import { registerErrorDiagnostics, writeBrowserError } from './diagnostics.js';
import { verifyRequest } from "./security.js";
import { closeContext, context, sessionContext } from "./browser/context-manager.js";
import { navigateToReadPage } from './browser/navigation.js';
import { soundfreshSelectors as sf } from "./selectors/soundfresh.js";
import { collectControls, rankCandidates } from "./selectors/heal.js";
import { Readable } from "node:stream";
import { authSelectors } from "./selectors/auth.js";
import { assertDraftOnly } from "./guards/draft-only.js";
import { loadRegistry } from "./selectors/registry.js";
import { extractRelease, extractReleaseLyrics } from "./soundfresh/extract.js";
import { earliestReleaseFirst, uploadedAtIso } from './soundfresh/pending-order.js';
import { advanceWizardStep, createDraft, enableStandardMonetization, setChoiceField, setPublisherField, setScopedRadio, setSearchField, setTextField, setTikTokPreRelease } from "./soundon/draft-driver.js";
import { findDraft, findDrafts } from "./soundon/draft-finder.js";
import { currentStep, recentSteps } from "./soundon/step-tracker.js";
import { reserveDraftCreation } from './soundon/draft-creation-guard.js';
import { dismissSoundOnTwoStepPrompt, sessionStateOnPage, waitForSessionStateOnPage } from './browser/session-validation.js';
import { findReleaseStatuses } from "./soundon/release-status-finder.js";
import { findLastUpdatedDates } from "./soundon/release-status-finder.js";
import { verifySoundfreshRelease } from "./soundfresh/verify-release.js";
import { rejectSoundfreshRelease } from "./soundfresh/reject-release.js";
import { moveSoundfreshReleaseToUploading } from "./soundfresh/upload-release.js";
import { moveSoundfreshReleaseToUnderReview } from "./soundfresh/review-release.js";
import { ensureSoundfreshEnglish } from './soundfresh/language.js';
import { scanProtectedReleases } from './soundfresh/protected-release-scan.js';
import { readDraftInventory } from './soundon/draft-inventory.js';
import { acquireSoundOnPage, captureSessionState, closeIdleSoundOnContext, soundOnSessionInUse } from './browser/shared-soundon.js';
import type { BrowserContext } from "playwright";
const app = Fastify({
    logger: {
        redact: [
            "req.headers.authorization",
            "req.headers.cookie",
            "body.password",
            "body.session",
        ],
    },
});
registerErrorDiagnostics(app);
const jobs = new Map<
    string,
    { status: string; cancelled: boolean; updatedAt: string }
>();
const activeJobContexts = new Map<string, BrowserContext>();
const activeSoundOnPages = new Map<string, import('playwright').Page>();
const activeSoundOnStatusPages = new Set<import('playwright').Page>();
const activeStatusContexts = new Set<BrowserContext>();
const browserLimitedPaths = new Set([
    "/v1/soundfresh/pending",
    "/v1/soundfresh/protected-scan",
    "/v1/soundfresh/releases/extract",
    "/v1/soundon/drafts/find",
    "/v1/soundon/drafts/find-many",
    "/v1/soundon/drafts/inventory",
    "/v1/soundon/drafts/delete-one",
    "/v1/soundon/reviews",
    "/v1/soundfresh/releases/verify-identifiers",
    "/v1/soundfresh/releases/upload-release",
    "/v1/soundon/drafts/create",
    "/v1/selectors/discover",
    "/v1/selectors/heal",
]);
const browserConcurrency = Math.min(3, Math.max(
    1,
    Number.parseInt(process.env.AUTOMATION_BROWSER_CONCURRENCY ?? "3", 10) || 3,
));
let activeBrowserOperations = 0;
const browserWaiters: Array<() => void> = [];

async function acquireBrowserSlot(): Promise<void> {
    if (activeBrowserOperations < browserConcurrency) {
        activeBrowserOperations += 1;
        return;
    }

    await new Promise<void>((resolve) => {
        browserWaiters.push(() => {
            activeBrowserOperations += 1;
            resolve();
        });
    });
}

function releaseBrowserSlot(req: any): void {
    if (!(req as any).releaseBrowserSlot) return;
    (req as any).releaseBrowserSlot = undefined;
    activeBrowserOperations = Math.max(0, activeBrowserOperations - 1);
    browserWaiters.shift()?.();
}

app.addHook("preHandler", async (req) => {
    const routeUrl = req.routeOptions.url;
    if (!routeUrl || !browserLimitedPaths.has(routeUrl)) return;

    // Status tracking must remain available while a long SoundOn draft upload
    // owns the main automation slot. Both operations use isolated Chromium
    // processes/session contexts, so Under Review discovery is safe to run in
    // parallel with the upload flow.
    if (
        routeUrl === "/v1/soundfresh/pending" &&
        ["under_review", "uploading"].includes((req.body as any)?.options?.release_status)
    ) return;

    await acquireBrowserSlot();
    (req as any).releaseBrowserSlot = true;
});
app.addHook("onResponse", async (req) => releaseBrowserSlot(req));
app.addHook("onError", async (req) => releaseBrowserSlot(req));
const baseUrl = (platform: string) =>
    platform === "soundfresh"
        ? (process.env.SOUNDFRESH_BASE_URL?.trim() || "https://cms.soundfresh.id")
        : (process.env.SOUNDON_BASE_URL?.trim() || "https://www.soundon.global");
const loginUrl = (platform: string) =>
    platform === "soundfresh"
        ? `${baseUrl(platform)}/login`
        : (process.env.SOUNDON_LOGIN_URL?.trim() ||
          `${baseUrl(platform)}/login?lang=en&region=ID`);
app.addHook("preParsing", async (req, reply, payload) => {
    const chunks: Buffer[] = [];
    for await (const chunk of payload) chunks.push(Buffer.from(chunk));
    const raw = Buffer.concat(chunks).toString();
    if (!verifyRequest(req.headers, raw))
        return reply
            .code(401)
            .send({ success: false, error: "INVALID_SIGNATURE" });
    return Readable.from(raw);
});
app.post("/v1/sessions/validate", async (req) => {
    const body = req.body as any;
    if (!['soundfresh', 'soundon'].includes(body.platform)) throw new Error('INVALID_PLATFORM');
    const sharedLease = body.platform === 'soundon' && body.session_state?.cookies?.length
        ? await acquireSoundOnPage(body.session_state) : null;
    const browser = sharedLease?.context ?? await sessionContext(body.session_state);
    try {
        const page = sharedLease?.page ?? await browser.newPage();
        await page.goto(body.platform === 'soundfresh' ? `${baseUrl('soundfresh')}/admin/releases` : `${baseUrl('soundon')}/library/list`, {
            waitUntil: "domcontentloaded",
        });
        await page.waitForTimeout(2_000);
        const status = await waitForSessionStateOnPage(page, body.platform);
        return { success: true, data: { valid: status === 'valid', status,
            ...(status === 'valid' ? { session_state: await captureSessionState(browser) } : {}) } };
    } finally {
        if (sharedLease) await sharedLease.release(); else await closeContext(browser);
    }
});
app.post("/v1/sessions/login", async (req, reply) => {
    const body = req.body as any;
    if (
        !["soundfresh", "soundon"].includes(body.platform) ||
        !body.email ||
        !body.password
    )
        return reply
            .code(422)
            .send({ success: false, error: "INVALID_LOGIN_REQUEST" });
    if (body.platform === 'soundon' && soundOnSessionInUse()) {
        return reply.code(409).send({ success: false, error: 'SOUNDON_SESSION_IN_USE:Wait for active uploads before logging in again.' });
    }
    if (body.platform === 'soundon' && !await closeIdleSoundOnContext()) {
        return reply.code(409).send({ success: false, error: 'SOUNDON_SESSION_IN_USE:Wait for active uploads before logging in again.' });
    }
    // Normal authentication is background-only. A genuine OTP/CAPTCHA is
    // reported to the operator instead of displaying a surprise login window.
    const browser = await sessionContext(undefined, { headless: true });
    try {
        const page = await browser.newPage();
        await page.goto(loginUrl(body.platform), {
            waitUntil: "domcontentloaded",
        });
        const selectors =
            body.platform === "soundfresh"
                ? authSelectors.soundfresh
                : authSelectors.soundon;
        await page
            .getByRole("button", { name: selectors.submit, exact: true })
            .waitFor({ state: "visible", timeout: 20_000 });
        if (body.platform === "soundon") {
            const tab = page.getByRole("tab", {
                name: authSelectors.soundon.emailTab,
            });
            if ((await tab.count()) === 1) await tab.click();
        }
        const emailInput =
            body.platform === "soundon"
                ? page.locator('input[type="email"][name="username"]')
                : page.getByLabel(selectors.email, { exact: true });
        const passwordInput =
            body.platform === "soundon"
                ? page.getByPlaceholder(selectors.password, { exact: true })
                : page.getByLabel(selectors.password, { exact: true });
        await emailInput.fill(body.email);
        await passwordInput.fill(body.password);
        await page
            .getByRole("button", { name: selectors.submit, exact: true })
            .click();

        // The login form may submit through JavaScript. Waiting for the current
        // document's load state can resolve immediately and incorrectly report
        // a failure before the authentication response has completed.
        await Promise.race([
            page.waitForURL((url) => !/login|sign-in/i.test(url.pathname), {
                timeout: 20_000,
            }),
            page
                .getByText(authSelectors.challenge)
                .first()
                .waitFor({ state: "visible", timeout: 20_000 }),
            page
                .getByText(authSelectors.invalidCredentials)
                .first()
                .waitFor({ state: "visible", timeout: 20_000 }),
        ]).catch(() => undefined);

        if (body.platform === 'soundon') await dismissSoundOnTwoStepPrompt(page);

        let challenge = await page
            .getByText(authSelectors.challenge)
            .first()
            .isVisible()
            .catch(() => false);
        const authenticatedRoute = (body.platform === "soundfresh"
            ? authSelectors.soundfresh
            : authSelectors.soundon).authenticatedUrl.test(new URL(page.url()).pathname);
        if (challenge && !authenticatedRoute) {
            return {
                success: true,
                data: {
                    manual_auth_required: true,
                    screenshot: await screenshot(page, "manual-auth"),
                },
            };
        }
        const invalidCredentials = await page
            .getByText(authSelectors.invalidCredentials)
            .first()
            .isVisible()
            .catch(() => false);
        if (invalidCredentials || /login|sign-in/i.test(page.url()))
            return reply
                .code(401)
                .send({ success: false, error: "AUTH_INVALID_CREDENTIALS" });
        return {
            success: true,
            data: {
                manual_auth_required: false,
                session_state: await captureSessionState(browser),
                landing_url: page.url(),
            },
        };
    } finally {
        await closeContext(browser);
    }
});
app.post('/v1/soundfresh/protected-scan', async (req, reply) => {
    const body = req.body as any;
    const browser = await sessionContext(body?.session_state);
    try {
        const page = await browser.newPage();
        await page.goto(process.env.SOUNDFRESH_RELEASES_URL ?? 'https://cms.soundfresh.id/v2/admin/releases');
        if (/\/login/i.test(page.url())) return reply.code(401).send({ success: false, error: 'AUTH_SESSION_EXPIRED' });
        await ensureSoundfreshEnglish(page);
        const scans = await scanProtectedReleases(page);
        return { success: true, data: { scans, session_state: await captureSessionState(browser) } };
    } finally {
        await closeContext(browser);
    }
});

app.post("/v1/soundfresh/pending", async (req, reply) => {
    const body = req.body as any;
    const requestedStatus = ["under_review", "uploading", "all"].includes(body?.options?.release_status)
        ? body.options.release_status
        : "pending";
    const requestedStatusPattern = requestedStatus === "under_review"
        ? /under\s*review/i
        : requestedStatus === "uploading" ? /upload(?:ing|\s*dsp)/i
        : requestedStatus === "all" ? /all\s*releases/i : /pending/i;
    const browser = await sessionContext(body.session_state);
    try {
        const page = await browser.newPage();
        await page.goto(
            process.env.SOUNDFRESH_RELEASES_URL ??
                "https://cms.soundfresh.id/admin/releases",
        );
        if (/\/login/i.test(page.url()))
            return reply
                .code(401)
                .send({ success: false, error: "AUTH_SESSION_EXPIRED" });
        await ensureSoundfreshEnglish(page);
        const statusTab = page.getByRole("tab", { name: requestedStatusPattern }).or(
            page.getByText(requestedStatusPattern, { exact: true }),
        ).filter({ visible: true }).first();
        await statusTab.click();
        const table = page.locator(`table#${requestedStatus}:visible, table:visible`).filter({ has: page.locator("tbody tr") }).first();
        await table.locator("tbody tr").first().waitFor({ timeout: 20_000 });
        const tableWrapper = table.locator('xpath=ancestor::div[contains(@class,"dataTables_wrapper") or contains(@class,"dt-container")]').first();

        // DataTables defaults to ten rows. Never force page length -1: some
        // Soundfresh deployments accept that API call but keep only ten rows
        // and disable pagination. Select the largest real option instead, then
        // let the pagination loop below visit every remaining page.
        const tableId = await table.getAttribute("id");
        const rowsBeforeExpansion = await table.locator("tbody tr").count();
        const lengthSelect = tableId
            ? page.locator(`select[name="${tableId}_length"]:visible`)
            : page.locator('select[name$="_length"]:visible');
        if (await lengthSelect.count()) {
            const values = await lengthSelect.first().locator("option").evaluateAll(
                (options) => options.map((option) => Number((option as HTMLOptionElement).value)),
            );
            const largest = values
                .filter((value) => Number.isFinite(value) && value > 0)
                .sort((a, b) => b - a)[0];
            if (largest) {
                await lengthSelect.first().selectOption(String(largest));
                if (tableId && largest > rowsBeforeExpansion) {
                    await page.waitForFunction(
                        ({ id, previous }) =>
                            document.querySelectorAll(`#${CSS.escape(id)} tbody tr`).length > previous,
                        { id: tableId, previous: rowsBeforeExpansion },
                        { timeout: 15_000 },
                    ).catch(() => undefined);
                }
                await page.waitForTimeout(300);
            }
        }

        req.log.info({
            tableId,
            visibleRows: await table.locator("tbody tr").count(),
            selectedPageLength: await lengthSelect.count()
                ? await lengthSelect.first().inputValue()
                : null,
        }, "Soundfresh pending table prepared");

        // Pre-upload duplicate checks use the DataTables search field instead
        // of reading every page in All Releases. A release is a duplicate only
        // when its exact title and primary artist occur in the same result row.
        const duplicateLookups = Array.isArray(body?.options?.duplicate_lookups)
            ? body.options.duplicate_lookups as Array<{ key?: unknown; title?: unknown; artist?: unknown }>
            : [];
        if (duplicateLookups.length) {
            const headers = (await table.locator("thead th").allInnerTexts()).map((value) => value.replace(/\s+/g, " ").trim().toLowerCase());
            const albumIndex = headers.findIndex((value) => /album|release/.test(value));
            const artistIndex = headers.findIndex((value) => /primary\s*artists?|artists?/.test(value));
            const normalizeDuplicate = (value: string) => value.normalize("NFKC").trim().replace(/\s+/g, " ").toLocaleLowerCase();
            const searchInput = tableWrapper.locator('input[type="search"]:visible, input[placeholder*="search" i]:visible').first();
            const matches: Record<string, { release_id: string; workflow_status: string }> = {};
            for (const lookup of duplicateLookups) {
                const key = String(lookup.key ?? "");
                const title = String(lookup.title ?? "").trim();
                const artist = String(lookup.artist ?? "").trim();
                if (!key || !title || !artist || !await searchInput.count()) continue;
                await searchInput.fill(title);
                await page.waitForTimeout(350);
                const rows = await table.locator("tbody tr").all();
                for (const row of rows) {
                    const rawCells = await row.locator("td").allInnerTexts();
                    const albumLines = (rawCells[albumIndex >= 0 ? albumIndex : 0] ?? "").split(/\r?\n/).map((value) => value.replace(/\s+/g, " ").trim()).filter(Boolean);
                    const rowTitle = albumLines[0] ?? "";
                    const rowArtist = (rawCells[artistIndex >= 0 ? artistIndex : -1] ?? albumLines[1] ?? "").split(/\r?\n/)[0]?.trim() ?? "";
                    if (normalizeDuplicate(rowTitle) !== normalizeDuplicate(title) || normalizeDuplicate(rowArtist) !== normalizeDuplicate(artist)) continue;
                    const href = await row.getByRole("link", { name: /view/i }).first().getAttribute("href").catch(() => null);
                    const id = (await row.getAttribute("data-id")) ?? href?.match(/\/(\d+)(?:[/?#]|$)/)?.[1] ?? "unknown";
                    matches[key] = { release_id: id, workflow_status: requestedStatus };
                    break;
                }
            }
            return { success: true, data: { matches, session_state: await captureSessionState(browser) } };
        }

        const requestedMax = Number(body?.options?.max_items);
        const max = Number.isFinite(requestedMax) && requestedMax > 0
            ? Math.floor(requestedMax)
            : Number.POSITIVE_INFINITY;
        const items: Array<{ release_id: string; title: string; primary_artist: string; detail_url: string; track_count: number; workflow_status: string; release_date: string | null; uploaded_at: string | null }> = [];
        const seen = new Set<string>();
        let pagesRead = 0;

        while (requestedStatus === 'pending' || items.length < max) {
            // A status tab may expose 100 rows per page but still contain more
            // releases.  Keep a defensive ceiling only to prevent a broken
            // DataTables control from looping forever; it is not a release
            // limit.
            if (pagesRead++ >= 10_000) {
                req.log.warn({ tableId, items: items.length }, "Soundfresh pagination safety limit reached");
                break;
            }
            const headers = (await table.locator("thead th").allInnerTexts()).map((value) =>
                value.replace(/\s+/g, " ").trim().toLowerCase(),
            );
            const trackIndex = headers.findIndex((value) => /number\s*of\s*tracks|tracks?/.test(value));
            const albumIndex = headers.findIndex((value) => /album|release/.test(value));
            const artistIndex = headers.findIndex((value) => /primary\s*artists?|artists?/.test(value));
            const statusIndex = headers.findIndex((value) => /release\s*status|status/.test(value));
            // The list label is "Release Date", while the release detail form
            // calls the same value "Planned Release Date".
            const releaseDateIndex = headers.findIndex((value) => /(?:planned\s*)?release\s*date/.test(value));
            const uploadedIndex = headers.findIndex((value) => /\b(?:upload(?:ed)?\s*(?:at|add|date)|date\s*uploaded|uploaded)\b/i.test(value));
            if (requestedStatus === 'pending' && releaseDateIndex < 0) throw new Error('SOUNDFRESH_UI_CHANGED:release_date_column: Kolom Release Date tidak ditemukan; urutan upload tidak dapat dipastikan.');
            const rows = await table.locator("tbody tr").all();

            for (const row of rows) {
                const rawCells = await row.locator("td").allInnerTexts();
                const cells = rawCells.map((value) =>
                    value.replace(/\s+/g, " ").trim(),
                );
                const trackCount = Number.parseInt(cells[trackIndex >= 0 ? trackIndex : 1] ?? "", 10);
                const status = cells[statusIndex >= 0 ? statusIndex : 2] ?? "";
                const includeMultiTrack = body?.options?.include_multi_track === true;
                // In the Uploading tab Soundfresh labels the row action/status
                // as "Upload DSP", not "Uploading". The selected tab is the
                // source of truth for those rows.
                if (trackCount < 1 || (!includeMultiTrack && trackCount !== 1) || (!['uploading', 'all'].includes(requestedStatus) && !requestedStatusPattern.test(status))) continue;

                const viewLink = row.getByRole("link", { name: /view/i }).first();
                const fallbackLink = row.locator('a[href*="release"], a[href*="/admin/"]').last();
                const link = (await viewLink.count()) ? viewLink : fallbackLink;
                const href = await link.getAttribute("href");
                if (!href) continue;

                const detailUrl = new URL(href, page.url()).toString();
                const releaseId =
                    (await row.getAttribute("data-id")) ??
                    detailUrl.match(/\/(\d+)(?:[/?#]|$)/)?.[1] ??
                    detailUrl;
                if (seen.has(releaseId)) continue;

                const albumCell = row.locator("td").nth(albumIndex >= 0 ? albumIndex : 0);
                const albumLinks = albumCell.locator("a");
                const linkedTitle = (await albumLinks.count())
                    ? (await albumLinks.first().textContent())?.trim()
                    : null;
                const albumLines = (rawCells[albumIndex >= 0 ? albumIndex : 0] ?? "")
                    .split(/\r?\n/).map((value) => value.replace(/\s+/g, " ").trim()).filter(Boolean);
                const title = linkedTitle || albumLines[0] || releaseId;
                const artistCell = artistIndex >= 0 ? (cells[artistIndex] ?? "") : (albumLines[1] ?? "");
                const primaryArtist = artistCell.split(/\r?\n/)[0]?.trim() ?? "";
                const normalizedStatus = status.toLocaleLowerCase().replace(/[^a-z0-9]+/g, "_").replace(/^_+|_+$/g, "");
                const workflowStatus = /upload(?:ing|\s*dsp)/i.test(status) ? "uploading"
                    : /under\s*review/i.test(status) ? "under_review"
                    : /pending/i.test(status) ? "pending"
                    : /revision/i.test(status) ? "revision"
                    : /reject/i.test(status) ? "rejected"
                    : /publish/i.test(status) ? "published"
                    : /draft/i.test(status) ? "draft"
                    : normalizedStatus;
                const releaseDate = releaseDateIndex >= 0
                    ? (cells[releaseDateIndex] ?? "").trim() || null
                    : null;
                seen.add(releaseId);
                const uploadedAt = uploadedIndex >= 0 ? uploadedAtIso(cells[uploadedIndex] ?? '') : null;
                items.push({ release_id: releaseId, title, primary_artist: primaryArtist, detail_url: detailUrl, track_count: trackCount, workflow_status: workflowStatus, release_date: releaseDate, uploaded_at: uploadedAt });
                if (requestedStatus !== 'pending' && items.length >= max) break;
            }

            const firstRowBefore = await table.locator("tbody tr").first().innerText().catch(() => "");
            const nextCandidates = tableWrapper.locator([
                // DataTables 1.x usually nests an anchor/button inside the
                // *_next element.  DataTables 2 can make *_next itself the
                // button, so include both forms.
                '[id$="_next"]:visible',
                '[id$="_next"] a:visible',
                '[id$="_next"] button:visible',
                'a.paginate_button.next:visible',
                'button.dt-paging-button.next:visible',
                'a[aria-label*="Next" i]:visible',
                'button[aria-label*="Next" i]:visible',
                'a[title*="Next" i]:visible',
                'button[title*="Next" i]:visible',
            ].join(','));
            const textNext = tableWrapper.locator('a:visible, button:visible').filter({ hasText: /^\s*(next|â€º|Â»|>)\s*$/i });
            const directNextCandidates = tableId
                ? page.locator(`#${tableId}_next:visible, #${tableId}_next a:visible, #${tableId}_next button:visible`)
                : page.locator('[id$="_next"]:visible, [id$="_next"] a:visible, [id$="_next"] button:visible');
            const globalNextCandidates = page.locator([
                '[id$="_next"]:visible',
                '[id$="_next"] a:visible',
                '[id$="_next"] button:visible',
                'a.paginate_button.next:visible',
                'button.dt-paging-button.next:visible',
                'a[aria-label*="Next" i]:visible',
                'button[aria-label*="Next" i]:visible',
            ].join(','));
            const next = (await directNextCandidates.count())
                ? directNextCandidates.last()
                : (await nextCandidates.count())
                    ? nextCandidates.last()
                    : (await textNext.count())
                        ? textNext.last()
                        : globalNextCandidates.last();
            const waitForDifferentFirstRow = async () => {
                for (let attempt = 0; attempt < 80; attempt++) {
                    const current = (await table.locator("tbody tr").first().innerText().catch(() => "")).trim();
                    if (current && current !== firstRowBefore.trim()) return true;
                    await page.waitForTimeout(100);
                }
                return false;
            };
            // Do not require a table id here: some Soundfresh accounts render
            // the Uploading table without one. Requiring an id silently ended
            // collection after its first page (often exactly 100 rows).
            const advancedWithDataTables = await table.evaluate((element) => {
                const jquery = (window as any).jQuery;
                if (!jquery?.fn?.DataTable?.isDataTable(element)) return false;
                const dataTable = jquery(element).DataTable();
                const info = dataTable.page.info();
                if (info.page >= info.pages - 1) return false;
                dataTable.page(info.page + 1).draw("page");
                return true;
            }).catch(() => false);
            if (advancedWithDataTables) {
                req.log.info({ tableId, pagesRead, items: items.length }, "Soundfresh page advanced through DataTables API");
                if (await waitForDifferentFirstRow()) continue;
            }
            if (advancedWithDataTables) {
                throw new Error("SOUNDFRESH_PAGINATION_STALLED: halaman Soundfresh tidak berubah; pengambilan belum lengkap.");
            }
            if (!(await next.count())) break;
            const nextClass = [
                (await next.getAttribute("class")) ?? "",
                (await next.locator("xpath=..").getAttribute("class")) ?? "",
            ].join(" ");
            const disabled = (await next.getAttribute("aria-disabled")) === "true" || /disabled/.test(nextClass);
            if (disabled) break;
            req.log.info({ tableId, pagesRead, items: items.length }, "Soundfresh DataTables API unavailable; next-page control fallback applied");
            await next.click({ timeout: 5_000 });
            if (!(await waitForDifferentFirstRow())) {
                throw new Error("SOUNDFRESH_PAGINATION_STALLED: halaman Soundfresh tidak berubah; pengambilan belum lengkap.");
            }
        }

        req.log.info({
            tableId,
            selectedPageLength: await lengthSelect.count() ? await lengthSelect.first().inputValue() : null,
            pagesRead,
            collectedItems: items.length,
        }, "Soundfresh release collection completed");
        const orderedItems = requestedStatus === 'pending' ? earliestReleaseFirst(items).slice(0, max) : items;
        return { success: true, data: { items: orderedItems, has_more: false, session_state: await captureSessionState(browser) } };
    } finally {
        await closeContext(browser);
    }
});
app.post("/v1/soundfresh/releases/lyrics", async (req, reply) => {
    const body = req.body as any;
    let url: URL;
    try { url = new URL(String(body.release_url)); } catch { return reply.code(422).send({ success: false, error: 'SOUNDFRESH_RELEASE_URL_REQUIRED' }); }
    if (url.origin !== new URL(baseUrl('soundfresh')).origin) return reply.code(422).send({ success: false, error: 'SOUNDFRESH_RELEASE_URL_INVALID' });
    const browser = await sessionContext(body.session_state);
    try {
        const page = await browser.newPage();
        await page.goto(url.toString(), { waitUntil: 'domcontentloaded' });
        if (/\/login/i.test(page.url())) return reply.code(401).send({ success: false, error: 'AUTH_SESSION_EXPIRED' });
        await ensureSoundfreshEnglish(page);
        const tracks = await extractReleaseLyrics(page);
        return { success: true, data: { tracks, session_state: await captureSessionState(browser) } };
    } finally { await closeContext(browser); }
});
app.post("/v1/soundfresh/releases/extract", async (req, reply) => {
    const body = req.body as any;
    const id = String(body.job_id);
    const browser = await sessionContext(body.session_state);
    if (jobs.get(id)?.cancelled) {
        await closeContext(browser);
        return reply.code(409).send({ success: false, error: "JOB_CANCELLED" });
    }
    activeJobContexts.set(id, browser);
    try {
        const page = await browser.newPage();
        await page.goto(body.release_url, { waitUntil: "domcontentloaded" });
        if (/\/login/i.test(page.url()))
            return reply
                .code(401)
                .send({ success: false, error: "AUTH_SESSION_EXPIRED" });
        try {
            await ensureSoundfreshEnglish(page);
            const metadata = await extractRelease(page, await loadRegistry());
            jobs.set(id, {
                status: "metadata_extracted",
                cancelled: false,
                updatedAt: new Date().toISOString(),
            });
            return { success: true, data: { ...metadata, session_state: await captureSessionState(browser) } };
        } catch (error) {
            jobs.set(id, {
                status: "needs_selector_discovery",
                cancelled: false,
                updatedAt: new Date().toISOString(),
            });
            return reply.code(501).send({
                success: false,
                error:
                    error instanceof Error
                        ? error.message
                        : "SELECTOR_DISCOVERY_REQUIRED",
            });
        }
    } finally {
        activeJobContexts.delete(id);
        await closeContext(browser);
    }
});
app.post("/v1/soundon/drafts/create", async (req, reply) => {
    const body = req.body as any;
    const id = String(body.job_id);
    try {
        assertDraftOnly(body.target_action);
    } catch {
        return reply
            .code(403)
            .send({ success: false, error: "DANGEROUS_ACTION_BLOCKED" });
    }
    const metadata = body.metadata ?? {};
    const duplicateTitle = String(metadata.title ?? "").trim();
    const duplicateArtist = String(metadata.primary_artist ?? metadata.artist ?? "").trim();
    if (!duplicateTitle || !duplicateArtist)
        return reply.code(422).send({ success: false, error: 'DRAFT_LOOKUP_METADATA_REQUIRED' });
    const trackCount = Math.max(
        1,
        Array.isArray(metadata.tracks) ? metadata.tracks.length : 1,
    );
    const isMultiTrackRelease = trackCount > 1;
    const singleCreateUrl = process.env.SOUNDON_CREATE_RELEASE_URL?.trim()
        || `${baseUrl("soundon")}/library/publish/single`;
    const draftsUrl = process.env.SOUNDON_DRAFTS_URL?.trim()
        || `${baseUrl("soundon")}/library/list?type=draft`;
    const releaseReservation = reserveDraftCreation(duplicateTitle, duplicateArtist);
    if (!releaseReservation) {
        return reply.code(409).send({ success: false, error: 'DRAFT_CREATION_IN_PROGRESS:Judul dan artis yang sama sedang diproses; draft baru tidak dibuat.' });
    }
    let lease: Awaited<ReturnType<typeof acquireSoundOnPage>>;
    try { lease = await acquireSoundOnPage(body.session_state); }
    catch (error) { releaseReservation(); throw error; }
    const browser = lease.context;
    const page = lease.page;
    if (jobs.get(id)?.cancelled) {
        await lease.release(); releaseReservation();
        return reply.code(409).send({ success: false, error: 'JOB_CANCELLED' });
    }
    activeSoundOnPages.set(id, page);
    try {

        // Last, authoritative duplicate guard inside the create request. This
        // closes the race between the queue-level lookup and opening SoundOn's
        // creation form.
        // Earlier batch checks are advisory: never bypass this live check.
        if (duplicateTitle && duplicateArtist) {
            await navigateToReadPage(page, draftsUrl);
            await page.waitForLoadState("networkidle", { timeout: 15_000 }).catch(() => undefined);
            if (/login|sign-in/i.test(page.url())) {
                return reply.code(401).send({ success: false, error: "AUTH_SESSION_EXPIRED" });
            }
            const duplicate = await findDraft(page, duplicateTitle, duplicateArtist);
            if (duplicate) {
                return {
                    success: true,
                    data: { ...duplicate, already_exists: true, session_state: await captureSessionState(browser) },
                };
            }
        }

        // Single and EP/Album are different SoundOn products. Never open a
        // multi-track job inside `/publish/single` and then try to morph that
        // form into an album: doing so leaves Single-only modals and steps in
        // the DOM. EP/Album starts from My Releases and explicitly chooses its
        // own release-type card; Single keeps the direct Single form.
        const entryUrl = isMultiTrackRelease ? draftsUrl : singleCreateUrl;
        if (page.url() !== entryUrl) {
            await navigateToReadPage(page, entryUrl);
        }
        await page.waitForLoadState("networkidle", { timeout: 15_000 }).catch(() => undefined);
        if (/login|sign-in/i.test(page.url()))
            return reply
                .code(401)
                .send({ success: false, error: "AUTH_SESSION_EXPIRED" });
        try {
            // Keep a bounded watchdog, but scale it for EP/album releases.
            // Each track has its own upload and metadata form; applying the
            // single-release limit to a 12-track album aborts healthy work.
            // Laravel and the queue worker use the same upper bound below.
            // hold the shared SoundOn session, causing every following job to
            // appear stuck.  Abort this page first and return a meaningful
            // worker error while the caller is still connected.
            let watchdog: NodeJS.Timeout | undefined;
            const operation = createDraft(
                page,
                await loadRegistry(),
                metadata,
                body.target_action,
            );
            // Large albums still configure track metadata sequentially in the
            // SoundOn UI. Give the initial asset upload fifteen minutes plus
            // three minutes per track, but never allow one stalled page to
            // block the only automation worker for hours.
            const watchdogMs = Math.max(1_800_000, 900_000 + trackCount * 180_000);
            const deadline = new Promise<never>((_resolve, reject) => {
                watchdog = setTimeout(() => {
                    reject(new Error(`SOUNDON_AUTOMATION_TIMEOUT:Draft processing exceeded ${Math.ceil(watchdogMs / 60_000)} minutes for ${trackCount} track(s); the SoundOn page stopped responding`));
                    void page.close().catch(() => undefined);
                }, watchdogMs);
            });
            const result = await Promise.race([operation, deadline]).finally(() => {
                if (watchdog) clearTimeout(watchdog);
            });
            return {
                success: true,
                data: { ...result, session_state: await captureSessionState(browser) },
            };
        } catch (error) {
            const code =
                error instanceof Error ? error.message : "DRAFT_SAVE_FAILED";
            const screenshotPath = await screenshot(page, "soundon-draft-error").catch(() => undefined);
            const step = currentStep(page);
            req.log.warn({ code, step }, "SoundOn draft creation failed");
            return reply
                .code(code.includes("DANGEROUS") ? 403 : 501)
                .send({
                    success: false,
                    error: code,
                    step,
                    recent_steps: recentSteps(page),
                    screenshot: screenshotPath ?? null,
                });
        }
    } finally {
        activeSoundOnPages.delete(id);
        try { await lease.release(); } finally { releaseReservation(); }
    }
});
app.post('/v1/soundon/drafts/delete-one', async (req, reply) => {
    const body = req.body as any;
    if (!/^\d{10,}$/.test(String(body?.draft_id ?? '')) || typeof body?.title !== 'string' || !body.title.trim()) {
        return reply.code(422).send({ success: false, error: 'DRAFT_IDENTITY_REQUIRED' });
    }
    const lease = await acquireSoundOnPage(body.session_state);
    const browser = lease.context;
    try {
        const page = lease.page;
        await page.goto(process.env.SOUNDON_DRAFTS_URL?.trim() || `${baseUrl('soundon')}/library/list?type=drafts`, { waitUntil: 'domcontentloaded' });
        if (/login|sign-in/i.test(page.url())) return reply.code(401).send({ success: false, error: 'AUTH_SESSION_EXPIRED' });
        const search = page.locator('#title:visible').first();
        await search.waitFor({ state: 'visible', timeout: 20000 });
        await search.fill(body.title);
        await search.press('Enter');
        const row = page.locator('tr.semi-table-row:visible').filter({ has: page.locator('.so-album-preview-item-title-text', { hasText: body.title }) });
        const target = row.and(page.locator(`tr[data-row-key="${body.draft_id}"]`));
        await target.waitFor({ state: 'visible', timeout: 20000 });
        const title = (await target.locator('.so-album-preview-item-title-text').innerText()).trim();
        if (title !== body.title.trim() || await target.count() !== 1) throw new Error('DRAFT_DELETE_IDENTITY_UNCONFIRMED');
        const buttons = target.locator('[aria-colindex="7"] button');
        if (await buttons.count() !== 2) throw new Error('DRAFT_DELETE_CONTROL_UNCONFIRMED');
        // Open the row's trash action only after the server-side preflight and
        // explicit operator confirmation; never use the bulk delete control.
        await buttons.nth(1).click();
        const dialog = page.locator('[role="dialog"]:visible, .semi-popconfirm:visible, .semi-modal:visible').filter({ hasText: /delete|remove/i });
        await Promise.race([
            dialog.first().waitFor({ state: 'visible', timeout: 15000 }),
            target.waitFor({ state: 'hidden', timeout: 15000 }),
        ]);
        if (await dialog.count()) {
            const confirm = dialog.last().getByRole('button', { name: /^(delete|remove|confirm|yes)$/i });
            if (await confirm.count() !== 1) throw new Error('DRAFT_DELETE_CONFIRMATION_UNCONFIRMED');
            await confirm.click();
        }
        await target.waitFor({ state: 'hidden', timeout: 20000 });
        // A hidden row alone can mean a loading screen or changed filter.
        // Confirm against a newly read, complete Drafts inventory instead.
        const remaining = await readDraftInventory(page);
        if (remaining.some(draft => draft.draft_id === body.draft_id)) throw new Error('DRAFT_DELETE_NOT_CONFIRMED');
        return { success: true, data: { deleted: true, session_state: await captureSessionState(browser) } };
    } finally { await lease.release(); }
});
app.post('/v1/soundon/drafts/inventory', async (req, reply) => {
    const body = req.body as any;
    const lease = await acquireSoundOnPage(body?.session_state);
    const browser = lease.context;
    try {
        const page = lease.page;
        await page.goto(process.env.SOUNDON_DRAFTS_URL?.trim() || `${baseUrl('soundon')}/library/list?type=drafts`, { waitUntil: 'domcontentloaded' });
        if (/login|sign-in/i.test(page.url())) return reply.code(401).send({ success: false, error: 'AUTH_SESSION_EXPIRED' });
        const drafts = await readDraftInventory(page);
        return { success: true, data: { drafts, session_state: await captureSessionState(browser) } };
    } finally { await lease.release(); }
});
app.post("/v1/soundon/drafts/find", async (req, reply) => {
    const body = req.body as any;
    if (typeof body.title !== "string" || typeof body.artist !== "string") {
        return reply.code(422).send({ success: false, error: "DRAFT_LOOKUP_METADATA_REQUIRED" });
    }

    const configuredUrl = process.env.SOUNDON_DRAFTS_URL?.trim();
    const urls = [configuredUrl || `${baseUrl("soundon")}/library/list?type=draft`];
    const lease = await acquireSoundOnPage(body.session_state);
    const browser = lease.context;
    try {
        const page = lease.page;
        for (const url of urls) {
            await page.goto(url, { waitUntil: "domcontentloaded" });
            await page.waitForLoadState("networkidle", { timeout: 15_000 }).catch(() => undefined);
            if (/login|sign-in/i.test(page.url())) {
                return reply.code(401).send({ success: false, error: "AUTH_SESSION_EXPIRED" });
            }
            const match = await findDraft(page, body.title, body.artist);
            if (match) return { success: true, data: { ...match, session_state: await captureSessionState(browser) } };
        }
        return { success: true, data: { found: false, session_state: await captureSessionState(browser) } };
    } finally {
        await lease.release();
    }
});
app.post("/v1/soundon/drafts/find-many", async (req, reply) => {
    const body = req.body as any;
    const lookups = Array.isArray(body.items) ? body.items.filter((item: any) =>
        typeof item?.key === "string" && typeof item?.title === "string" && typeof item?.artist === "string") : [];
    if (!lookups.length) return { success: true, data: { matches: {} } };
    const lease = await acquireSoundOnPage(body.session_state);
    const browser = lease.context;
    try {
        const page = lease.page;
        await page.goto(process.env.SOUNDON_DRAFTS_URL?.trim() || `${baseUrl("soundon")}/library/list?type=draft`, { waitUntil: "domcontentloaded" });
        await page.waitForLoadState("networkidle", { timeout: 15_000 }).catch(() => undefined);
        if (/login|sign-in/i.test(page.url())) return reply.code(401).send({ success: false, error: "AUTH_SESSION_EXPIRED" });
        return { success: true, data: { matches: await findDrafts(page, lookups), session_state: await captureSessionState(browser) } };
    } finally {
        await lease.release();
    }
});
app.post("/v1/soundon/reviews", async (req, reply) => {
    const body = req.body as any;
    const lookups = Array.isArray(body.items) ? body.items.filter((item: any) =>
        typeof item?.key === "string" && typeof item?.title === "string" && typeof item?.artist === "string") : [];
    if (!lookups.length) return { success: true, data: { matches: {} } };
    const lease = await acquireSoundOnPage(body.session_state);
    const browser = lease.context;
    activeSoundOnStatusPages.add(lease.page);
    try {
        const page = lease.page;
        await page.goto(process.env.SOUNDON_RELEASES_URL?.trim() || baseUrl("soundon") + "/library/list", { waitUntil: "domcontentloaded" });
        await page.waitForLoadState("networkidle", { timeout: 15_000 }).catch(() => undefined);
        if (/login|sign-in/i.test(page.url())) return reply.code(401).send({ success: false, error: "AUTH_SESSION_EXPIRED" });
        const matches = await findLastUpdatedDates(page, lookups);
        return { success: true, data: { matches, session_state: await captureSessionState(browser) } };
    } catch (error) {
        const code = error instanceof Error ? error.message : "SOUNDON_REVIEW_FETCH_FAILED";
        req.log.warn({ code }, "SoundOn review list collection failed");
        return reply.code(501).send({ success: false, error: code });
    } finally {
        activeSoundOnStatusPages.delete(lease.page);
        await lease.release();
    }
});
app.post("/v1/soundon/releases/statuses", async (req, reply) => {
    const body = req.body as any;
    const lookups = Array.isArray(body.items) ? body.items.filter((item: any) =>
        typeof item?.key === "string" && typeof item?.title === "string" && typeof item?.artist === "string") : [];
    if (!lookups.length) return { success: true, data: { matches: {} } };
    const lease = await acquireSoundOnPage(body.session_state, { waitTimeoutMs: 20_000 });
    const browser = lease.context;
    activeSoundOnStatusPages.add(lease.page);
    try {
        const page = lease.page;
        await page.goto(process.env.SOUNDON_RELEASES_URL?.trim() || `${baseUrl("soundon")}/library/list`, { waitUntil: "domcontentloaded" });
        await page.waitForLoadState("networkidle", { timeout: 15_000 }).catch(() => undefined);
        if (/login|sign-in/i.test(page.url())) return reply.code(401).send({ success: false, error: "AUTH_SESSION_EXPIRED" });
        req.log.info({
            url: page.url(),
            tabs: await page.getByRole("tab").allInnerTexts().catch(() => []),
            buttons: (await page.getByRole("button").allInnerTexts().catch(() => [])).slice(0, 30),
            placeholders: await page.locator("input:visible").evaluateAll((inputs) => inputs.map((input) => input.getAttribute("placeholder") || input.getAttribute("aria-label") || input.getAttribute("type") || "")),
            sampleRows: (await page.locator('tr:visible, [role="row"]:visible').allInnerTexts().catch(() => [])).slice(0, 5),
        }, "SoundOn release status page prepared");
        return { success: true, data: { matches: await findReleaseStatuses(page, lookups, body.strict_artist === true), session_state: await captureSessionState(browser) } };
    } finally {
        activeSoundOnStatusPages.delete(lease.page);
        await lease.release();
    }
});
app.post("/v1/soundfresh/releases/review", async (req, reply) => {
    const body = req.body as any;
    if (body.aggregator !== "SoundOn" || !body.draft_id)
        return reply
            .code(422)
            .send({ success: false, error: "DRAFT_VERIFICATION_REQUIRED" });
    let target: URL;
    try {
        target = new URL(String(body.release_url ?? ""));
    } catch {
        return reply.code(422).send({ success: false, error: "SOUNDFRESH_RELEASE_URL_REQUIRED" });
    }
    if (target.origin !== new URL(baseUrl("soundfresh")).origin)
        return reply.code(403).send({ success: false, error: "DOMAIN_NOT_ALLOWED" });

    const browser = await sessionContext(body.session_state);
    try {
        const page = await browser.newPage();
        await page.goto(target.href, { waitUntil: "domcontentloaded" });
        await page.waitForLoadState("networkidle", { timeout: 15_000 }).catch(() => undefined);
        if (/login|sign-in/i.test(page.url()))
            return reply.code(401).send({ success: false, error: "AUTH_SESSION_EXPIRED" });
        await moveSoundfreshReleaseToUnderReview(page, "SoundOn", String(body.draft_id));
        return { success: true, data: { reviewed: true, status: "under_review" } };
    } catch (error) {
        const code = error instanceof Error ? error.message : "SOUNDFRESH_REVIEW_FAILED";
        req.log.warn({ code, releaseUrl: target.href }, "Soundfresh review release failed");
        return reply.code(422).send({ success: false, error: code });
    } finally {
        await closeContext(browser);
    }
});
app.post("/v1/soundfresh/releases/verify-identifiers", async (req, reply) => {
    const body = req.body as any;
    const releaseUrl = String(body.release_url ?? "");
    const upc = String(body.upc ?? "").trim();
    const isrcs = Array.isArray(body.isrcs)
        ? body.isrcs.map((value: unknown) => String(value).trim().toUpperCase()).filter(Boolean)
        : [];
    let target: URL;
    try {
        target = new URL(releaseUrl);
    } catch {
        return reply.code(422).send({ success: false, error: "SOUNDFRESH_RELEASE_URL_REQUIRED" });
    }
    if (target.origin !== new URL(baseUrl("soundfresh")).origin)
        return reply.code(403).send({ success: false, error: "DOMAIN_NOT_ALLOWED" });
    if (!/^\d{12,13}$/.test(upc) || !isrcs.length || isrcs.some((isrc: string) => !/^[A-Z]{2}[A-Z0-9]{3}\d{7}$/.test(isrc)))
        return reply.code(422).send({ success: false, error: "UPC_ISRC_VALIDATION_FAILED" });

    const browser = await sessionContext(body.session_state);
    try {
        const page = await browser.newPage();
        await navigateToReadPage(page, target.href);
        await page.waitForLoadState("networkidle", { timeout: 15_000 }).catch(() => undefined);
        if (/login|sign-in/i.test(page.url()))
            return reply.code(401).send({ success: false, error: "AUTH_SESSION_EXPIRED" });
        await verifySoundfreshRelease(page, { upc, isrcs });
        return { success: true, data: { verified: true } };
    } catch (error) {
        const code = error instanceof Error ? error.message : "SOUNDFRESH_VERIFY_FAILED";
        req.log.warn({ code, releaseUrl }, "Soundfresh release verification failed");
        return reply.code(501).send({ success: false, error: code });
    } finally {
        await closeContext(browser);
    }
});
app.post("/v1/soundfresh/releases/reject", async (req, reply) => {
    const body = req.body as any;
    const reason = String(body.reason ?? "").trim();
    let target: URL;
    try {
        target = new URL(String(body.release_url ?? ""));
    } catch {
        return reply.code(422).send({ success: false, error: "SOUNDFRESH_RELEASE_URL_REQUIRED" });
    }
    if (target.origin !== new URL(baseUrl("soundfresh")).origin)
        return reply.code(403).send({ success: false, error: "DOMAIN_NOT_ALLOWED" });
    if (!reason) return reply.code(422).send({ success: false, error: "REJECTION_REASON_REQUIRED" });

    const browser = await sessionContext(body.session_state);
    try {
        const page = await browser.newPage();
        await page.goto(target.href, { waitUntil: "domcontentloaded" });
        await page.waitForLoadState("networkidle", { timeout: 15_000 }).catch(() => undefined);
        if (/login|sign-in/i.test(page.url()))
            return reply.code(401).send({ success: false, error: "AUTH_SESSION_EXPIRED" });
        await ensureSoundfreshEnglish(page);
        await rejectSoundfreshRelease(page, reason);
        return { success: true, data: { rejected: true } };
    } catch (error) {
        const code = error instanceof Error ? error.message : "SOUNDFRESH_REJECT_FAILED";
        req.log.warn({ code, releaseUrl: target.href }, "Soundfresh release rejection failed");
        return reply.code(422).send({ success: false, error: code });
    } finally {
        await closeContext(browser);
    }
});
app.post("/v1/soundfresh/releases/upload-release", async (req, reply) => {
    const body = req.body as any;
    let target: URL;
    try {
        target = new URL(String(body.release_url ?? ""));
    } catch {
        return reply.code(422).send({ success: false, error: "SOUNDFRESH_RELEASE_URL_REQUIRED" });
    }
    if (target.origin !== new URL(baseUrl("soundfresh")).origin)
        return reply.code(403).send({ success: false, error: "DOMAIN_NOT_ALLOWED" });

    const browser = await sessionContext(body.session_state);
    try {
        const page = await browser.newPage();
        await page.goto(target.href, { waitUntil: "domcontentloaded" });
        await page.waitForLoadState("networkidle", { timeout: 15_000 }).catch(() => undefined);
        if (/login|sign-in/i.test(page.url()))
            return reply.code(401).send({ success: false, error: "AUTH_SESSION_EXPIRED" });
        await ensureSoundfreshEnglish(page);
        await moveSoundfreshReleaseToUploading(page);
        return { success: true, data: { status: "uploading" } };
    } catch (error) {
        const code = error instanceof Error ? error.message : "SOUNDFRESH_UPLOAD_RELEASE_FAILED";
        req.log.warn({ code, releaseUrl: target.href }, "Soundfresh Upload Release failed");
        return reply.code(501).send({ success: false, error: code });
    } finally {
        await closeContext(browser);
    }
});
// Read-only: lists what is visible on a page whose step failed and ranks likely replacements. Never clicks or fills.
app.post("/v1/selectors/heal", async (req, reply) => {
    const body = req.body as any;
    if (!["soundfresh", "soundon"].includes(body.platform))
        return reply.code(422).send({ success: false, error: "INVALID_PLATFORM" });
    const target = new URL(String(body.url));
    if (target.origin !== new URL(baseUrl(body.platform)).origin)
        return reply.code(403).send({ success: false, error: "DOMAIN_NOT_ALLOWED" });
    const expected = Array.isArray(body.expected) ? body.expected.map(String).slice(0, 8) : [];
    const step = String(body.step ?? "").slice(0, 120);
    const browser = await sessionContext(body.session_state);
    try {
        const page = await browser.newPage();
        await page.goto(target.href, { waitUntil: "domcontentloaded" });
        await page.waitForTimeout(body.platform === "soundon" ? 8_000 : 3_000);
        if (/login|sign-in/i.test(page.url()))
            return reply.code(401).send({ success: false, error: "AUTH_SESSION_EXPIRED" });
        const controls = await collectControls(page);
        return { success: true, data: { candidates: rankCandidates(controls, expected, step), controls: controls.map((control) => control.name) } };
    } finally {
        await closeContext(browser);
    }
});

app.post("/v1/selectors/discover", async (req, reply) => {
    const body = req.body as any;
    if (!["soundfresh", "soundon"].includes(body.platform))
        return reply
            .code(422)
            .send({ success: false, error: "INVALID_PLATFORM" });
    const target = new URL(String(body.url));
    const allowed = new URL(baseUrl(body.platform));
    if (target.origin !== allowed.origin)
        return reply
            .code(403)
            .send({ success: false, error: "DOMAIN_NOT_ALLOWED" });
    const browser = await sessionContext(body.session_state);
    try {
        const page = await browser.newPage();
        await page.goto(target.href, { waitUntil: "domcontentloaded" });
        await page.waitForTimeout(body.platform === "soundon" ? 8_000 : 3_000);
        if (/login|sign-in/i.test(page.url()))
            return reply
                .code(401)
                .send({ success: false, error: "AUTH_SESSION_EXPIRED" });
        if (body.platform === "soundfresh") {
            const trackInformation = page.getByRole("button", {
                name: "Track Information",
                exact: true,
            });
            if ((await trackInformation.count()) === 1) {
                await trackInformation.click();
                await page.waitForTimeout(500);
            }
            const trackAccordions = page.locator("h2.accordion-header button");
            const trackCount = Math.min(await trackAccordions.count(), 10);
            for (let index = 0; index < trackCount; index++) {
                await trackAccordions.nth(index).click();
            }
            if (trackCount > 0) await page.waitForTimeout(500);
        }
        if (body.platform === "soundon") {
            const maybeLater = page.getByRole("button", {
                name: "Maybe later",
                exact: true,
            });
            if ((await maybeLater.count()) === 1) {
                await maybeLater.click();
                await page.waitForTimeout(500);
            }
            if (
                [
                    "#discover-upload",
                    "#discover-album",
                    "#discover-album-track",
                    "#discover-single",
                    "#discover-single-genre",
                    "#discover-single-language",
                    "#discover-single-language-thai",
                    "#discover-single-artist",
                    "#discover-single-explicit",
                    "#discover-single-contributors",
                    "#discover-single-production",
                    "#discover-single-lyricists",
                    "#discover-pre-release",
                    "#discover-single-label",
                    "#discover-publishing",
                    "#discover-monetization",
                ].includes(target.hash)
            ) {
                const uploadMusic = page.getByRole("button", {
                    name: /^(Upload|Upload your music)$/i,
                });
                if ((await uploadMusic.count()) === 1) {
                    await uploadMusic.click();
                    await page.waitForTimeout(2_000);
                }
            }
            if (["#discover-album", "#discover-album-track"].includes(target.hash)) {
                const album = page
                    .getByRole("button", { name: /^(?:EP\s*\/\s*Album|Album|EP)$/i })
                    .or(page.getByText(/^(?:EP\s*\/\s*Album|Album|EP)$/i, { exact: true }))
                    .filter({ visible: true })
                    .first();
                if (!(await album.count())) {
                    throw new Error(`SOUNDON_UI_CHANGED:ep_album_option:url=${page.url()}`);
                }
                await album.click({ timeout: 20_000 });
                await page.waitForTimeout(5_000);
            }
            if (target.hash === "#discover-album-track") {
                await setTextField(page, "Title", "SoundMatic Album Test");
                await setChoiceField(page, "Title language", "English");
                await setChoiceField(page, "Genre", "Pop");
                await setSearchField(page, "Primary artists", "RND");
                const coverPath = target.searchParams.get("cover") ?? "";
                if (!coverPath) throw new Error("DISCOVERY_ASSET_MISSING:cover");
                const coverInput = page.locator('input[type="file"].semi-upload-hidden-input').first();
                await coverInput.setInputFiles(coverPath);
                await page.waitForTimeout(3_000);
                const newRelease = page.getByText(/No, I want to distribute a new release/i).first();
                if (await newRelease.count()) await newRelease.click({ force: true });
                await advanceWizardStep(page);
                await page.getByText("Track information", { exact: true })
                    .filter({ visible: true }).first()
                    .waitFor({ state: "visible", timeout: 30_000 });
                const audioPaths = [target.searchParams.get("audio"), target.searchParams.get("audio2")]
                    .filter((value): value is string => Boolean(value));
                if (audioPaths.length) {
                    for (const audioPath of audioPaths) {
                        const chooserPromise = page.waitForEvent("filechooser");
                        await page.getByRole("button", { name: "Add Tracks", exact: true }).click();
                        const chooser = await chooserPromise;
                        await chooser.setFiles(audioPath);
                        await page.waitForTimeout(12_000);
                    }
                }
            }
            if (
                ["#discover-single", "#discover-single-genre", "#discover-single-language", "#discover-single-language-thai", "#discover-single-artist", "#discover-single-explicit", "#discover-single-contributors", "#discover-single-production", "#discover-single-lyricists", "#discover-single-label", "#discover-pre-release", "#discover-publishing", "#discover-monetization"].includes(
                    target.hash,
                )
            ) {
                const singleSong = page.getByText("Single Song", {
                    exact: true,
                });
                if ((await singleSong.count()) === 1) {
                    await singleSong.click();
                    await page.waitForTimeout(3_000);
                }
            }
            if (target.hash === "#discover-single-genre") {
                const genreLabel = page
                    .locator(".soundon-formik-field-label")
                    .filter({ hasText: /^Genre$/ })
                    .first();
                if (await genreLabel.count()) {
                    let container = genreLabel.locator("..");
                    for (let depth = 0; depth < 4; depth++) {
                        const controls = container.locator(
                            'input:not([type="hidden"]),[role="combobox"],.semi-select-content-wrapper',
                        );
                        if (await controls.count()) {
                            await controls.first().click({ force: true });
                            await page.waitForTimeout(500);
                            break;
                        }
                        container = container.locator("..");
                    }
                }
            }
            if (target.hash === "#discover-single-language") {
                const languageLabel = page
                    .locator(".soundon-formik-field-label")
                    .filter({ hasText: /^Title language$/ })
                    .first();
                if (await languageLabel.count()) {
                    let container = languageLabel.locator("..");
                    for (let depth = 0; depth < 4; depth++) {
                        const control = container.locator('input:not([type="hidden"]),[role="combobox"]');
                        if (await control.count()) {
                            await control.first().click();
                            await page.waitForTimeout(500);
                            break;
                        }
                        container = container.locator("..");
                    }
                }
            }
            if (target.hash === "#discover-single-language-thai") {
                await setChoiceField(page, "Title language", "à¹„à¸—à¸¢ (Thai)");
            }
            if (target.hash === "#discover-single-artist") {
                const artistLabel = page
                    .locator(".soundon-formik-field-label")
                    .filter({ hasText: /^Primary artists$/ })
                    .first();
                if (await artistLabel.count()) {
                    let container = artistLabel.locator("..");
                    for (let depth = 0; depth < 5; depth++) {
                        const add = container.getByRole("button", { name: "Add", exact: true });
                        if (await add.count()) {
                            await add.first().click();
                            await page.waitForTimeout(500);
                            const dialog = page.locator("dialog:visible").last();
                            const select = dialog.locator(
                                ".semi-select-content-wrapper:visible,[role=combobox]:visible",
                            );
                            if (await select.count()) {
                                await select.first().click({ force: true });
                                const input = dialog.locator('input[type="text"]:visible');
                                if (await input.count()) {
                                    await input.first().fill("Rytma Band");
                                    await page.waitForTimeout(1_000);
                                    const create = page.locator(
                                        ".semi-select-option-list-outer-bottom-slot:visible",
                                    );
                                    if (await create.count()) {
                                        await create.first().click({ force: true });
                                        await page.waitForTimeout(1_000);
                                        const createProfiles = dialog
                                            .locator("label.semi-radio")
                                            .filter({
                                                hasText: "Create and link to a new artist ID",
                                            });
                                        for (
                                            let profile = 0;
                                            profile < (await createProfiles.count());
                                            profile++
                                        ) {
                                            await createProfiles.nth(profile).click();
                                        }
                                        await page.waitForTimeout(500);
                                        const submit = dialog.getByRole("button", {
                                            name: "Submit",
                                            exact: true,
                                        });
                                        if (await submit.count()) {
                                            await submit.first().click({ force: true });
                                            await page.waitForTimeout(5_000);
                                        }
                                    }
                                }
                            }
                            break;
                        }
                        container = container.locator("..");
                    }
                }
            }
            if (
                ["#discover-single-contributors", "#discover-single-production", "#discover-single-lyricists"].includes(
                    target.hash,
                )
            ) {
                if (target.hash === "#discover-single-lyricists") {
                    await setSearchField(
                        page,
                        "Songwriters",
                        "Hendie Hari Syaputra",
                        false,
                    );
                }
                const wantedLabel =
                    target.hash === "#discover-single-contributors"
                        ? "Contributors"
                        : target.hash === "#discover-single-lyricists"
                          ? "Lyricists"
                        : "Production and additional contributors";
                const discoveryEntries = target.hash === "#discover-single-contributors"
                    ? [{ name: "Syafriadi,.S.Sos", role: "Vocalist" }]
                    : target.hash === "#discover-single-lyricists"
                      ? [{ name: "Hendie Hari Syaputra", role: "Songwriter" }]
                      : [
                          { name: "Thya", role: "Producer" },
                          { name: "Ihsan NR", role: "Creative Director" },
                          { name: "Sauqia", role: "Studio" },
                          { name: "Firda NA", role: "Vocal designer" },
                      ];
                for (const entry of discoveryEntries) {
                    await setSearchField(
                        page,
                        wantedLabel,
                        entry.name,
                        target.hash === "#discover-single-lyricists",
                        0,
                        entry.role,
                    );
                }
            }
            if (target.hash === "#discover-single-label") {
                await setTextField(page, "Record label", "Soundfresh.ID", false);
            }
            if (target.hash === "#discover-pre-release") {
                const releaseSettings = page
                    .getByText("Release Settings", { exact: true })
                    .filter({ visible: true });
                if (await releaseSettings.count()) {
                    await releaseSettings.first().click({ force: true });
                    await page.waitForTimeout(1_000);
                }
                await setTextField(page, "Planned release date", "2026-08-31", true);
                await setTextField(page, "Release date", "2026-08-31", true);
                await setTikTokPreRelease(page, "2026-08-22");
                await advanceWizardStep(page);
                const moreReleaseOptions = page
                    .getByText("More release options", { exact: true })
                    .filter({ visible: true });
                await moreReleaseOptions.first().click({ force: true });
                await page.waitForTimeout(1_000);
                await enableStandardMonetization(page, "2026-08-22");
                await advanceWizardStep(page);

                // Re-open both steps after they were committed. This catches
                // values that only appeared in the DOM but were not retained
                // by SoundOn's controlled form state.
                const back = page.getByRole("button", { name: "Back", exact: true })
                    .filter({ visible: true });
                await back.last().click();
                await page.waitForTimeout(700);
                await page.getByText("Monetization options", { exact: true })
                    .filter({ visible: true }).first().click({ force: true });
                const youtubeDate = page.getByText("Pre-release date", { exact: true })
                    .filter({ visible: true }).last();
                await youtubeDate.waitFor({ state: "visible", timeout: 10_000 });
                const youtubeValues = await page.locator('input:visible')
                    .evaluateAll((inputs) => inputs.map((input) => (input as HTMLInputElement).value));
                const youtubeMidnight = page.getByText(/12:00\s*AM|00:00/i)
                    .filter({ visible: true });
                if (!youtubeValues.includes("2026-08-22") ||
                    !(await youtubeMidnight.count())) {
                    throw new Error(`SOUNDON_PRE_RELEASE_NOT_COMMITTED:youtube:${youtubeValues.join("|")}`);
                }
                await screenshot(page, "selector-soundon-youtube-pre-release");

                await back.last().click();
                await page.getByText("TikTok pre-release", { exact: true })
                    .filter({ visible: true }).first()
                    .waitFor({ state: "visible", timeout: 10_000 });
                const tiktokValues = await page.locator('input:visible')
                    .evaluateAll((inputs) => inputs.map((input) => (input as HTMLInputElement).value));
                const tiktokMidnight = page.getByText(/12:00\s*AM|00:00/i)
                    .filter({ visible: true });
                if (!tiktokValues.includes("2026-08-22") ||
                    !(await tiktokMidnight.count())) {
                    throw new Error(`SOUNDON_PRE_RELEASE_NOT_COMMITTED:tiktok:${tiktokValues.join("|")}`);
                }
            }
            if (target.hash === "#discover-publishing") {
                const moreReleaseOptions = page
                    .getByText("More release options", { exact: true })
                    .filter({ visible: true });
                if (await moreReleaseOptions.count()) {
                    await moreReleaseOptions.first().click({ force: true });
                    await page.waitForTimeout(2_000);
                }
                const publishing = page
                    .getByText("Publishing rights", { exact: true })
                    .filter({ visible: true });
                await publishing
                    .first()
                    .waitFor({ state: "visible", timeout: 10_000 });
                await setPublisherField(page, "Soundfresh.ID");
                await setScopedRadio(
                    page,
                    "What percentage of this track was written or composed by you?",
                    "100%",
                );
                await setScopedRadio(
                    page,
                    "Does this track have an existing publishing administrator or publisher?",
                    "No",
                );
            }
            if (target.hash === "#discover-monetization") {
                const moreReleaseOptions = page
                    .getByText("More release options", { exact: true })
                    .filter({ visible: true });
                if (await moreReleaseOptions.count()) {
                    await moreReleaseOptions.first().click({ force: true });
                    await page.waitForTimeout(1_000);
                }
                await setPublisherField(page, "Soundfresh.ID");
                await setScopedRadio(
                    page,
                    "What percentage of this track was written or composed by you?",
                    "100%",
                );
                await setScopedRadio(
                    page,
                    "Does this track have an existing publishing administrator or publisher?",
                    "No",
                );
                await enableStandardMonetization(page);
                await page.waitForTimeout(1_000);
            }
            if (target.hash === "#discover-single-explicit") {
                const instrumental = page
                    .locator(".soundon-formik-field-label")
                    .filter({ hasText: /^Instrumental$/ })
                    .first();
                if (await instrumental.count()) {
                    let container = instrumental.locator("..");
                    for (let depth = 0; depth < 4; depth++) {
                        const no = container.getByText("No", { exact: true });
                        if (await no.count()) {
                            await no.first().click();
                            await page.waitForTimeout(500);
                            break;
                        }
                        container = container.locator("..");
                    }
                }
                const explicit = page
                    .locator(".soundon-formik-field-label")
                    .filter({ hasText: /^Explicit$/ })
                    .first();
                if (await explicit.count()) {
                    let container = explicit.locator("..");
                    for (let depth = 0; depth < 4; depth++) {
                        const control = container.locator(
                            'input:not([type="hidden"]),[role="combobox"],.semi-select-content-wrapper',
                        );
                        if (await control.count()) {
                            await control.first().click({ force: true });
                            await page.waitForTimeout(500);
                            break;
                        }
                        container = container.locator("..");
                    }
                }
            }
            if (target.hash === "#discover-release-settings") {
                const next = page.getByRole("button", {
                    name: "Next",
                    exact: true,
                });
                if (await next.count()) {
                    await next.first().click({ timeout: 5_000 }).catch(() => undefined);
                    await page.waitForTimeout(1_000);
                }
                const later = page.getByRole("button", {
                    name: "Later",
                    exact: true,
                });
                if (await later.count()) {
                    await later.first().click({ timeout: 5_000 }).catch(() => undefined);
                    await page.waitForTimeout(2_000);
                }
                const releaseSettings = page
                    .getByText("Release Settings", { exact: true })
                    .filter({ visible: true });
                if (await releaseSettings.count()) {
                    await releaseSettings
                        .first()
                        .evaluate((element: HTMLElement) => element.click())
                        .catch(() => undefined);
                    await page.waitForTimeout(3_000);
                }
                const releaseDateLabel = page
                    .locator(".soundon-formik-field-label:visible")
                    .filter({ hasText: /Release date|Planned release date/i })
                    .first();
                if (await releaseDateLabel.count()) {
                    const dateInput = releaseDateLabel
                        .locator("..")
                        .locator('input[type="text"]:visible')
                        .first();
                    if (await dateInput.count()) {
                        await dateInput.click({ force: true });
                        await page.waitForTimeout(1_000);
                    }
                }
            }
        }
        const controls = await page.evaluate(() =>
            Array.from(
                document.querySelectorAll(
                    'input,select,textarea,button,[role="button"],[role="tab"],[role="listbox"],[role="option"],.semi-select-option-list *',
                ),
            )
                .slice(0, 250)
                .map((node: any) => ({
                    tag: node.tagName.toLowerCase(),
                    type: node.getAttribute("type"),
                    checked:
                        typeof node.checked === "boolean"
                            ? node.checked
                            : null,
                    disabled:
                        typeof node.disabled === "boolean"
                            ? node.disabled
                            : null,
                    name: node.getAttribute("name"),
                    placeholder: node.getAttribute("placeholder"),
                    value:
                        "value" in node && typeof node.value === "string"
                            ? node.value
                            : null,
                    id: node.id || null,
                    testId: node.getAttribute("data-testid"),
                    role: node.getAttribute("role"),
                    className:
                        typeof node.className === "string"
                            ? node.className.slice(0, 180)
                            : null,
                    label:
                        node.getAttribute("aria-label") ||
                        node.labels?.[0]?.textContent?.trim() ||
                        null,
                    text:
                        node.tagName.toLowerCase() === "button" ||
                        node.getAttribute("role")
                            ? node.textContent?.trim().slice(0, 120)
                            : null,
                })),
        );
        const textBlocks = await page.evaluate(() =>
            Array.from(
                document.querySelectorAll(
                    "main h1,main h2,main h3,main h4,main h5,main p,main dt,main dd,main th,main td,main label,main [class*='label'],main [class*='value'],.content-wrapper h1,.content-wrapper h2,.content-wrapper h3,.content-wrapper p,.content-wrapper dt,.content-wrapper dd,.content-wrapper th,.content-wrapper td,.content-wrapper label,.content-wrapper [class*='label'],.content-wrapper [class*='value'],.semi-portal *",
                ),
            )
                .filter((node: any) => {
                    const style = window.getComputedStyle(node);
                    return (
                        style.display !== "none" &&
                        style.visibility !== "hidden" &&
                        node.getBoundingClientRect().width > 0 &&
                        node.getBoundingClientRect().height > 0
                    );
                })
                .slice(0, 500)
                .map((node: any) => ({
                    tag: node.tagName.toLowerCase(),
                    id: node.id || null,
                    className:
                        typeof node.className === "string"
                            ? node.className.slice(0, 180)
                            : null,
                    text: node.textContent
                        ?.replace(/\s+/g, " ")
                        .trim()
                        .slice(0, 500),
                }))
                .filter((node: any) => node.text),
        );
        const links = await page.evaluate(() =>
            Array.from(document.querySelectorAll("a[href]"))
                .filter((node: any) => {
                    const style = window.getComputedStyle(node);
                    return (
                        style.display !== "none" &&
                        style.visibility !== "hidden"
                    );
                })
                .slice(0, 300)
                .map((node: any) => {
                    const url = new URL(node.href, window.location.href);
                    return {
                        text: node.textContent
                            ?.replace(/\s+/g, " ")
                            .trim()
                            .slice(0, 180),
                        origin: url.origin,
                        path: url.pathname,
                        className:
                            typeof node.className === "string"
                                ? node.className.slice(0, 180)
                                : null,
                        download: node.getAttribute("download"),
                    };
                }),
        );
        return {
            success: true,
            data: {
                url: page.url(),
                title: await page.title(),
                controls,
                textBlocks,
                links,
                screenshot: await screenshot(page, `selector-${body.platform}`),
            },
        };
    } finally {
        await closeContext(browser);
    }
});
app.get("/v1/jobs/:jobId", async (req, reply) => {
    const state = jobs.get((req.params as any).jobId);
    return state
        ? { success: true, data: state }
        : reply.code(404).send({ success: false, error: "JOB_NOT_FOUND" });
});
app.post("/v1/jobs/:jobId/cancel", async (req) => {
    const id = (req.params as any).jobId;
    const current = jobs.get(id) ?? {
        status: "unknown",
        cancelled: false,
        updatedAt: new Date().toISOString(),
    };
    jobs.set(id, {
        ...current,
        status: "cancelled",
        cancelled: true,
        updatedAt: new Date().toISOString(),
    });
    const active = activeJobContexts.get(id);
    if (active) {
        await closeContext(active);
        if (activeJobContexts.get(id) === active) activeJobContexts.delete(id);
    }
    const soundOnPage = activeSoundOnPages.get(id);
    if (soundOnPage) await soundOnPage.close().catch(() => undefined);
    return { success: true, data: jobs.get(id) };
});
app.post("/v1/jobs/:jobId/prepare", async (req, reply) => {
    const id = String((req.params as any).jobId);
    if (activeJobContexts.has(id) || activeSoundOnPages.has(id)) {
        return reply.code(409).send({ success: false, error: "JOB_ALREADY_RUNNING" });
    }
    jobs.set(id, { status: "ready", cancelled: false, updatedAt: new Date().toISOString() });
    return { success: true, data: jobs.get(id) };
});
app.post("/v1/jobs/cancel-all", async () => {
    await Promise.allSettled([...activeSoundOnPages.values()].map(page => page.close()));
    activeSoundOnPages.clear();
    await Promise.allSettled([...activeSoundOnStatusPages.values()].map(page => page.close()));
    activeSoundOnStatusPages.clear();
    const contexts = [...new Set([...activeJobContexts.values(), ...activeStatusContexts.values()])];
    activeJobContexts.clear();
    activeStatusContexts.clear();
    await Promise.allSettled(contexts.map((context) => closeContext(context)));
    return { success: true, data: { cancelled_contexts: contexts.length } };
});
async function screenshot(page: any, prefix: string): Promise<string> {
    const { mkdir } = await import("node:fs/promises");
    const { resolve } = await import("node:path");
    const dir = resolve("storage", "screenshots");
    await mkdir(dir, { recursive: true });
    const path = resolve(dir, `${prefix}-${Date.now()}.png`);
    await page.screenshot({ path, fullPage: true });
    return path;
}
app.listen({ host: "127.0.0.1", port: Number(process.env.PORT ?? 3100) }).catch(error => {
    writeBrowserError(error.message, { stack: error.stack });
    app.log.error(error);
    process.exitCode = 1;
});
