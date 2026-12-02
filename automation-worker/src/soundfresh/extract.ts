import type { Locator, Page } from "playwright";
import { mkdir, writeFile } from "node:fs/promises";
import { randomUUID } from "node:crypto";
import path from "node:path";
import type { Registry } from "../selectors/registry.js";
import { locate, readField } from "../selectors/registry.js";

type FieldMap = Record<string, string>;

/** Soundfresh shows its lyrics button in the UI language: "Show/Hide Lyrics" or "Tampilkan/Sembunyikan Lirik". */
export const LYRICS_TOGGLE_NAME = /(?:show|tampilkan)\s*\/\s*(?:hide|sembunyikan)\s+(?:lyrics|lirik)/i;

export const cleanArtist = (value: string | undefined): string =>
    String(value ?? "")
        .replace(/\blanguage\b/gi, "")
        .replace(/\s+/g, " ")
        .trim();

/**
 * Soundfresh renders each primary artist as a separate visual row. textContent
 * merges those rows ("MARCIANOBLEKT3ZNO"), while innerText preserves the line
 * breaks. Keep those boundaries so SoundOn receives individual artist names.
 */
export function normalizePrimaryArtists(value: string | undefined): string {
    return String(value ?? "")
        .split(/\r?\n/)
        .map((artist) => cleanArtist(artist))
        .filter((artist, index, all) => artist.length > 0 && all.indexOf(artist) === index)
        .join(", ");
}

export function preReleaseValue(fields: FieldMap): string | null {
    const entry = Object.entries(fields).find(([label]) => {
        const normalized = label.toLowerCase().replace(/[^a-z0-9]+/g, " ").trim();
        return normalized.includes("pre release") && normalized.includes("date") &&
            (normalized.includes("tiktok") || normalized.includes("youtube"));
    });

    return entry?.[1]?.trim() || null;
}

const parseBoolean = (value: string | undefined): boolean =>
    /^(?:yes|explicit)$/i.test(String(value ?? "").trim());

const normalizeIdentifier = (value: string | undefined): string | null => {
    const normalized = String(value ?? "")
        .trim()
        .replace(/[\s-]+/g, "")
        .toUpperCase();
    return /^[A-Z]{2}[A-Z0-9]{3}\d{7}$/.test(normalized) ? normalized : null;
};

const normalizeUpc = (value: string | undefined): string | null => {
    const normalized = String(value ?? "").trim().replace(/[\s-]+/g, "");
    return /^\d{12,13}$/.test(normalized) ? normalized : null;
};

/** Open and read only the lyrics belonging to this track, preserving line breaks. */
export async function extractTrackLyrics(track: Locator): Promise<string | null> {
    // Bootstrap accordions may close the previous track when the next one opens.
    // Reopen this track immediately before looking for its visible lyrics button.
    const header = track.locator(':scope > .accordion-header button').first();
    if (await header.count() && await header.getAttribute('aria-expanded') !== 'true') {
        await header.click({ timeout: 8_000 });
    }
    const toggle = track.getByRole('button', { name: LYRICS_TOGGLE_NAME })
        .or(track.getByRole('link', { name: LYRICS_TOGGLE_NAME })).first();
    // Wait for the track's collapse animation before deciding it has no lyrics.
    const existingToggle = track.getByRole('button', { name: LYRICS_TOGGLE_NAME, includeHidden: true })
        .or(track.getByRole('link', { name: LYRICS_TOGGLE_NAME, includeHidden: true })).first();
    if (await existingToggle.count()) {
        try { await existingToggle.waitFor({ state: 'visible', timeout: 8_000 }); }
        catch { throw new Error('SOUNDFRESH_UI_CHANGED:lyrics_toggle_not_visible'); }
    }
    if (!await toggle.count()) {
        const field = track.locator('textarea[name*="lyric" i], textarea[id*="lyric" i]').first();
        return await field.count() ? (await field.inputValue()).replace(/\r\n?/g, '\n').trim() || null : null;
    }
    const readLyrics = () => toggle.evaluate((button) => {
        const root = button.closest('.accordion-item');
        if (!root) return null;
        const target = button.getAttribute('aria-controls') || button.getAttribute('data-bs-target') ||
            button.getAttribute('data-target') || button.getAttribute('href');
        let content: Element | null = null;
        if (target) {
            const id = target.replace(/^.*#/, '');
            const match = document.getElementById(id);
            // An explicitly linked modal may live outside the accordion, but
            // never read a target belonging to a different track.
            if (match && (root.contains(match) || (!match.closest('.accordion-item') && match.matches('[role="dialog"], dialog, .modal')))) content = match;
        }
        if (!content) {
            let current: Element | null = button;
            while (current && current !== root && !content) {
                let next = current.nextElementSibling;
                while (next && !content) {
                    if (next.matches('.collapse, [id*="lyric" i], [class*="lyric" i], pre, textarea')) content = next;
                    else content = next.querySelector('.collapse, [id*="lyric" i], [class*="lyric" i], pre, textarea');
                    next = next.nextElementSibling;
                }
                current = current.parentElement;
            }
        }
        if (!content) return null;
        if (!(content as HTMLElement).getClientRects().length) return null;
        const input = content.matches('textarea') ? content : content.querySelector('textarea');
        const textContent = content.querySelector('.modal-body, [class*="lyrics-content" i]') ?? content;
        const value = input ? (input as HTMLTextAreaElement).value : (textContent as HTMLElement).innerText;
        return (value ?? '').replace(/\r\n?/g, '\n').trim();
    });
    // Soundfresh's toggle does not always expose aria-expanded. Read an already
    // open box first so retries do not hide it again.
    let result = await readLyrics();
    if (result === null) {
        try { await toggle.click({ timeout: 8_000 }); }
        catch { throw new Error('SOUNDFRESH_UI_CHANGED:lyrics_toggle_not_visible'); }
    }
    // Soundfresh may reveal the box before its text arrives. A visible but
    // empty box is not yet evidence that this track has no lyrics.
    if (!result) {
        const deadline = Date.now() + 5_000;
        do {
            result = await readLyrics();
            if (result) break;
            await track.page().waitForTimeout(100);
        } while (Date.now() < deadline);
    }
    if (result === null) throw new Error('SOUNDFRESH_UI_CHANGED:lyrics_content');
    const target = (await toggle.getAttribute('aria-controls')) || (await toggle.getAttribute('data-bs-target')) || (await toggle.getAttribute('data-target')) || '';
    const targetId = target.replace(/^.*#/, '');
    const dialog = track.page().locator('[role="dialog"]:visible, dialog:visible, .modal:visible')
        .filter({ has: track.page().locator(`[id=${JSON.stringify(targetId)}]`) })
        .or(targetId ? track.page().locator(`[id=${JSON.stringify(targetId)}]:is([role="dialog"],dialog,.modal):visible`) : track.page().locator(':not(*)'));
    if (await dialog.count() === 1) {
        const close = dialog.first().getByRole('button', { name: /^(?:close|tutup)$/i }).or(dialog.first().locator('[data-bs-dismiss="modal"], .btn-close')).first();
        if (await close.count()) await close.click();
        else await track.page().keyboard.press('Escape');
        await dialog.first().waitFor({ state: 'hidden', timeout: 5_000 });
    }
    return result || null;
}

/** Read lyrics from the visible Soundfresh track panels without downloading audio. */
export async function extractReleaseLyrics(page: Page): Promise<Array<{ title: string; lyrics: string | null }>> {
    await openTrackPanels(page);
    const tracks = page.locator('.accordion-item');
    const result: Array<{ title: string; lyrics: string | null }> = [];
    for (let index = 0; index < await tracks.count(); index++) {
        const track = tracks.nth(index);
        const title = await track.locator('tr').evaluateAll(rows => {
            for (const row of rows) {
                const cells = row.querySelectorAll(':scope > td');
                if (cells.length >= 2 && /^title$/i.test(cells[0]?.textContent?.trim() ?? '')) return cells[1]?.textContent?.trim() ?? '';
            }
            return '';
        });
        if (!title) throw new Error(`SOUNDFRESH_UI_CHANGED:lyrics_track_title:${index + 1}`);
        result.push({ title, lyrics: await extractTrackLyrics(track) });
    }
    return result;
}

export async function extractRelease(
    page: Page,
    registry: Registry,
): Promise<Record<string, unknown>> {
    if (registry.soundfresh.configured) {
        return extractFromRegistry(page, registry);
    }

    return extractSoundfreshDetail(page);
}

async function extractFromRegistry(
    page: Page,
    registry: Registry,
): Promise<Record<string, unknown>> {
    const result: Record<string, unknown> = {};
    for (const [key, field] of Object.entries(
        registry.soundfresh.releaseFields,
    ))
        result[key] = await readField(page, field);
    const tracks = [];
    if (registry.soundfresh.tracksContainer) {
        const rows = locate(page, registry.soundfresh.tracksContainer);
        const count = await rows.count();
        for (let index = 0; index < count; index++) {
            const row = rows.nth(index);
            const track: Record<string, unknown> = {};
            for (const [key, field] of Object.entries(
                registry.soundfresh.trackFields,
            ))
                track[key] = await readField(row, field);
            tracks.push(track);
        }
    }
    result.tracks = tracks;
    return result;
}

async function openTrackPanels(page: Page): Promise<void> {
    const trackInformation = page.getByRole("button", {
        name: "Track Information",
        exact: true,
    });
    if ((await trackInformation.count()) === 1 && await trackInformation.getAttribute('aria-expanded') !== 'true') {
        await trackInformation.click({ timeout: 8_000 });
        await page.waitForTimeout(300);
    }

    const accordions = page.locator("h2.accordion-header button");
    const accordionCount = Math.min(await accordions.count(), 100);
    for (let index = 0; index < accordionCount; index++) {
        const button = accordions.nth(index);
        if (await button.getAttribute('aria-expanded') !== 'true') await button.click({ timeout: 8_000 });
    }
    if (accordionCount > 0) await page.waitForTimeout(300);
}

async function extractSoundfreshDetail(
    page: Page,
): Promise<Record<string, unknown>> {
    await openTrackPanels(page);

    const trackItems = page.locator('.accordion-item');
    const lyricsByTrack: (string | null)[] = [];
    for (let index = 0; index < await trackItems.count(); index++) {
        lyricsByTrack.push(await extractTrackLyrics(trackItems.nth(index)));
    }

    let clickedCover: { url: string; filename: string; worker_local_path: string } | null = null;
    const coverButton = page
        .getByRole("link", { name: /album cover/i })
        .or(page.getByRole("button", { name: /album cover/i }))
        .first();
    if ((await coverButton.count()) > 0) {
        const downloadPromise = page.waitForEvent("download", { timeout: 30_000 });
        await coverButton.click({ timeout: 15_000 });
        const download = await downloadPromise;
        const directory = path.resolve("storage", "extracted-assets");
        await mkdir(directory, { recursive: true });
        const suggested = download.suggestedFilename() || "cover.jpg";
        const extension = path.extname(suggested).toLowerCase();
        const filename = /\.(?:jpe?g|png)$/i.test(extension) ? suggested : "cover.jpg";
        const destination = path.join(directory, `${randomUUID()}${path.extname(filename) || ".jpg"}`);
        await download.saveAs(destination);
        clickedCover = { url: download.url(), filename, worker_local_path: destination };
    }

    const raw = await page.evaluate(() => {
        const text = (node: Element | null | undefined): string =>
            (node?.textContent ?? "").replace(/\s+/g, " ").trim();
        const primaryArtistText = (node: Element | null | undefined): string =>
            ((node as HTMLElement | null)?.innerText ?? node?.textContent ?? "").trim();
        const rowsToMap = (root: ParentNode): Record<string, string> => {
            const values: Record<string, string> = {};
            for (const row of Array.from(root.querySelectorAll("tr"))) {
                const cells = Array.from(row.querySelectorAll(":scope > td"));
                if (cells.length < 2) continue;
                const key = text(cells[0]);
                const value = /^(?:primary artists?|featured artists?|contributors|production\s*\/\s*engineering|authors?|songwriters?)$/i.test(key)
                    ? primaryArtistText(cells[1])
                    : text(cells[1]);
                if (key && value && (!values[key] || values[key].trim() === ""))
                    values[key] = value;
            }
            return values;
        };
        const absoluteUrl = (candidate: string | null): string => {
            if (!candidate) return "";
            try {
                return new URL(candidate, window.location.href).href;
            } catch {
                return "";
            }
        };
        const findDownload = (root: ParentNode, pattern: RegExp) => {
            const anchors = Array.from(root.querySelectorAll("a[href]"));
            const match = anchors.find((anchor) =>
                pattern.test(
                    `${text(anchor)} ${(anchor as HTMLAnchorElement).href}`,
                ),
            ) as HTMLAnchorElement | undefined;
            return match
                ? {
                      url: absoluteUrl(match.getAttribute("href")),
                      filename: text(match),
                  }
                : { url: "", filename: "" };
        };

        const releaseRoot = document.querySelector("main") ?? document;
        const releaseRows: Record<string, string> = {};
        for (const row of Array.from(releaseRoot.querySelectorAll("tr"))) {
            if (row.closest(".accordion-item")) continue;
            const cells = Array.from(row.querySelectorAll(":scope > td"));
            if (cells.length < 2) continue;
            const key = text(cells[0]);
            const value = /^(?:primary artists?|featured artists?|contributors|production\s*\/\s*engineering|authors?|songwriters?)$/i.test(key)
                ? primaryArtistText(cells[1])
                : text(cells[1]);
            if (
                key &&
                value &&
                (!releaseRows[key] || releaseRows[key].trim() === "")
            )
                releaseRows[key] = value;
        }

        const cover = findDownload(releaseRoot, /album cover|cover.*download/i);
        if (cover.url && !/\.(?:jpe?g|png)$/i.test(cover.filename)) {
            cover.filename = "cover.jpg";
        }
        if (!cover.url) {
            const coverImage = Array.from(
                releaseRoot.querySelectorAll("img[src]"),
            )
                .filter(
                    (image: any) =>
                        image.naturalWidth >= 500 && image.naturalHeight >= 500,
                )
                .sort(
                    (a: any, b: any) => b.naturalWidth - a.naturalWidth,
                )[0] as HTMLImageElement | undefined;
            if (coverImage) {
                cover.url = absoluteUrl(coverImage.getAttribute("src"));
                cover.filename =
                    cover.url.split("/").pop()?.split("?")[0] || "cover.jpg";
            }
        }

        const trackItems = Array.from(
            releaseRoot.querySelectorAll(".accordion-item"),
        );
        const tracks = trackItems.map((item, index) => {
            const fields = rowsToMap(item);
            const audio = findDownload(
                item,
                /(?:^|\s)track(?:\s|$)|full track/i,
            );
            if (!/\.(?:wav|flac)$/i.test(audio.filename)) {
                const filename = Array.from(item.querySelectorAll("p"))
                    .map(text)
                    .find((value) => /\.(?:wav|flac)$/i.test(value));
                audio.filename = filename ?? `track-${index + 1}.wav`;
            }
            const trimmedAudio = findDownload(item, /trimmed|tiktok\s*cut/i);
            if (!/\.(?:wav|flac)$/i.test(trimmedAudio.filename)) {
                const trimmedFilename = Array.from(item.querySelectorAll("p,span,div"))
                    .map(text)
                    .find((value) => /(?:tiktok|trimmed)[^\n]*\.(?:wav|flac)/i.test(value));
                const filenameMatch = trimmedFilename?.match(/Trimmed Track\s+(.+?\.(?:wav|flac))/i);
                trimmedAudio.filename = filenameMatch?.[1] ?? `track-${index + 1}-trimmed.wav`;
            }
            return { fields, audio, trimmedAudio };
        });

        return {
            title: text(releaseRoot.querySelector("h2.fw-bold")),
            release: releaseRows,
            cover,
            tracks,
        };
    });
    if (clickedCover) raw.cover = clickedCover;

    // PHP/cURL on some Windows installations cannot validate Soundfresh's
    // certificate chain. Download protected audio through the authenticated
    // Playwright context, which is also the session that discovered the URL.
    const assetDirectory = path.resolve("storage", "extracted-assets");
    await mkdir(assetDirectory, { recursive: true });
    const downloads = raw.tracks.flatMap(track => [track.audio, track.trimmedAudio])
        .filter(asset => asset.url && /\.(?:wav|flac)$/i.test(asset.filename));
    let nextDownload = 0;
    // Two transfers per release avoid serially downloading all 22 files of
    // an 11-track album. Assign results to their original objects, never to
    // completion-order indexes, so master and clip remain paired.
    const results = await Promise.allSettled(Array.from({ length: Math.min(2, downloads.length) }, async () => {
        while (nextDownload < downloads.length) {
            const asset = downloads[nextDownload++]!;
            const started = Date.now();
            const response = await page.request.get(asset.url, { timeout: 300_000 });
            try {
                if (!response.ok()) {
                    throw new Error(`ASSET_DOWNLOAD_FAILED: Soundfresh returned HTTP ${response.status()} for ${asset.filename}`);
                }
                const extension = path.extname(asset.filename).toLowerCase();
                const destination = path.join(assetDirectory, `${randomUUID()}${extension}`);
                await writeFile(destination, await response.body());
                Object.assign(asset, { worker_local_path: destination });
                console.info(JSON.stringify({ event: 'soundfresh_asset_download', release: raw.title, file: asset.filename, elapsed_ms: Date.now() - started }));
            } finally {
                // Playwright retains response bodies unless disposed. Large
                // albums otherwise keep every WAV in browser-worker memory.
                await response.dispose();
            }
        }
    }));
    const failure = results.find((result): result is PromiseRejectedResult => result.status === 'rejected');
    if (failure) throw failure.reason;

    const tracks = raw.tracks.map(({ fields, audio, trimmedAudio }, index) => ({
        position: index + 1,
        title: fields.Title ?? `Track ${index + 1}`,
        title_language: fields["Title language"] ?? null,
        language: fields["Lyrics Language"] ?? fields["Title language"] ?? null,
        lyrics: lyricsByTrack[index] ?? null,
        version: fields.Version ?? null,
        genre: fields.Genre ?? raw.release.Genre ?? null,
        subgenre: fields.Subgenre ?? raw.release.Subgenre ?? null,
        isrc: normalizeIdentifier(fields.ISRC),
        instrumental: parseBoolean(fields.Instrumental),
        explicit: parseBoolean(
            fields["Explicit content"] ??
                fields["Explicit Content"] ??
                fields.Explicit,
        ),
        primary_artist: normalizePrimaryArtists(fields["Primary artists"]),
        featured_artists: cleanArtist(fields["Featured artists"]) || null,
        // Depending on the release type, Soundfresh renders songwriter
        // credits either inside each track accordion or once at release level.
        // Carry the release-level value down so Composer/Lyricist roles are
        // preserved when creating the SoundOn draft.
        songwriters:
            fields.Author || fields.Authors || fields.Songwriter ||
            raw.release.Songwriter || raw.release.Songwriters || raw.release.Author || null,
        contributors: fields.Contributors || null,
        production_contributors: fields["Production / Engineering"] || null,
        audio: {
            url: audio.url,
            filename: audio.filename,
            worker_local_path: (audio as { worker_local_path?: string }).worker_local_path,
        },
        tiktok_audio: {
            url: trimmedAudio.url,
            filename: trimmedAudio.filename,
            worker_local_path: (trimmedAudio as { worker_local_path?: string }).worker_local_path,
        },
    }));

    const releaseType =
        tracks.length <= 1 ? "single" : tracks.length <= 6 ? "ep" : "album";

    return {
        title: raw.title,
        version: raw.release.Version || null,
        primary_artist: normalizePrimaryArtists(raw.release["Primary Artists"]),
        release_type: releaseType,
        genre: raw.release.Genre,
        subgenre: raw.release.Subgenre || null,
        title_language: raw.release["Title Language"] || null,
        language: raw.release["Title Language"] || null,
        release_date: raw.release["Planned Release Date"],
        pre_release_date: preReleaseValue(raw.release),
        upc: normalizeUpc(raw.release.UPC),
        original_release_date:
            raw.release["Original Released Date"] ||
            raw.release["Original Release Date"] ||
            null,
        record_label: raw.release["Record Label"] || null,
        cover: raw.cover,
        tracks,
    };
}
