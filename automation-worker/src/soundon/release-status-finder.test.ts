import { describe, expect, it } from "vitest";
import { chromium } from "playwright";
import { candidateFor, detectReleaseStatus, findReleaseStatuses, parseRejectionReason } from "./release-status-finder.js";

describe("parseRejectionReason", () => {
    it("reads every rejection bullet from the SoundOn release warning", () => {
        const text = [
            "The track Karma Tak Lagi Bisa Dipercaya was not approved due to the following reason(s):",
            "· Instrumental: track with lyrics cannot be marked as instrumental",
            "· Cover art: text is unreadable",
            "Track Information",
            "This text must not be included",
        ].join("\n");

        expect(parseRejectionReason(text)).toBe([
            "Instrumental: track with lyrics cannot be marked as instrumental",
            "Cover art: text is unreadable",
        ].join("\n"));
    });
});

describe("detectReleaseStatus", () => {
    it("detects Live when the row starts with the release title", () => {
        expect(detectReleaseStatus("Ampuni Aku\nA. Robi Firdaus\n2026-09-06\nLive")).toBe("live");
    });
});

describe("findReleaseStatuses", () => {
    it('checks later pages when SoundOn returns fuzzy titles for a confirmed search', async () => {
        const browser = await chromium.launch({ headless: true, executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE });
        try {
            const page = await browser.newPage();
            await page.route('http://soundon.test/search*', route => route.fulfill({ contentType: 'application/json', body: '{}' }));
            await page.route('http://soundon.test/', route => route.fulfill({ contentType: 'text/html', body: `<input placeholder="Find release by album name or artist name"><table><tbody></tbody></table><button aria-label="Next" disabled onclick="document.querySelector('tbody').innerHTML='<tr><td>My Girl<br>HarmoniX Band Medan</td><td>Under Review</td></tr>';this.disabled=true">Next</button>
                <script>document.querySelector('input').oninput=async e=>{history.replaceState(null,'','/?searchKey='+encodeURIComponent(e.target.value));await fetch('/search');document.querySelector('tbody').innerHTML='<tr><td>Another Girl<br>Other Artist</td><td>Live</td></tr>';document.querySelector('button').disabled=false;}</script>` }));
            await page.goto('http://soundon.test/');
            const matches = await findReleaseStatuses(page, [{ key: '4416', title: 'My Girl', artist: 'HarmoniX Band Medan' }]);
            expect(matches['4416']).toMatchObject({ found: true, status: 'under_review' });
        } finally { await browser.close(); }
    }, 15000);
    it('does not accept a temporary No Result while the search response is pending', async () => {
        const browser = await chromium.launch({ headless: true, executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE });
        try {
            const page = await browser.newPage();
            await page.route('http://soundon.test/search*', async route => {
                await new Promise(resolve => setTimeout(resolve, 3100));
                await route.fulfill({ contentType: 'application/json', body: JSON.stringify({ title: 'My Girl' }) });
            });
            await page.route('http://soundon.test/', route => route.fulfill({ contentType: 'text/html', body: `<input placeholder="Find release by album name or artist name"><table><tbody><tr><td>Other Song<br>Other Artist</td><td>Live</td></tr></tbody></table>
                <script>document.querySelector('input').oninput=async()=>{document.querySelector('tbody').innerHTML='<tr><td class="semi-empty">No Result</td></tr>';await fetch('/search?q=MyGirl');document.querySelector('tbody').innerHTML='<tr><td>My Girl<br>HarmoniX Band Medan</td><td>Under Review</td></tr>';}</script>` }));
            await page.goto('http://soundon.test/');
            const matches = await findReleaseStatuses(page, [{ key: '4416', title: 'My Girl', artist: 'HarmoniX Band Medan' }]);
            expect(matches['4416']).toMatchObject({ found: true, status: 'under_review' });
        } finally { await browser.close(); }
    }, 15000);
    it('finds Delivered with a leading checkbox and full artist in a title attribute', async () => {
        const browser = await chromium.launch({ headless: true, executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE });
        try {
            const page = await browser.newPage();
            await page.setContent(`<table><thead><tr><th></th><th>Title</th><th>Tracks</th><th>Status</th></tr></thead><tbody>
                <tr data-row-key="7712024909908609032"><td><input type="checkbox"></td><td><div class="so-album-preview-item-title-text">First Creek Road</div><span title="Randall Ray Coulter">Randall Ray Co...</span></td><td>1</td><td>Delivered</td></tr>
                </tbody></table>`);
            const matches = await findReleaseStatuses(page, [{ key: '4499', title: 'First Creek Road', artist: 'Randall Ray Coulter' }]);
            expect(matches['4499']).toMatchObject({ found: true, release_id: '7712024909908609032', status: 'delivery' });
        } finally { await browser.close(); }
    }, 10000);
    it('uses the title header when checkbox rows have no SoundOn-specific classes', async () => {
        const browser = await chromium.launch({ headless: true, executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE });
        try {
            const page = await browser.newPage();
            await page.setContent('<table><thead><tr><th></th><th>Title</th><th>Status</th></tr></thead><tbody><tr><td><input type="checkbox"></td><td>My Girl<br>HarmoniX Band Medan</td><td>Under Review</td></tr></tbody></table>');
            const matches = await findReleaseStatuses(page, [{ key: '4416', title: 'My Girl', artist: 'HarmoniX Band Medan' }]);
            expect(matches['4416']).toMatchObject({ found: true, status: 'under_review' });
        } finally { await browser.close(); }
    }, 10000);
    it('does not match another artist just because a title is unique', async () => {
        const browser = await chromium.launch({ headless: true, executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE });
        try {
            const page = await browser.newPage();
            await page.setContent('<table><tbody><tr><td>My Girl<br>Other Band</td><td>Under Review</td></tr></tbody></table>');
            expect(await candidateFor(page, 'My Girl', 'HarmoniX Band Medan')).toBeNull();
        } finally { await browser.close(); }
    }, 10000);
    it('preserves verified matches when another release has an unknown status', async () => {
        const browser = await chromium.launch({ headless: true, executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE });
        try {
            const page = await browser.newPage();
            await page.setContent('<table><tbody><tr><td>First Creek Road<br>Randall Ray Coulter</td><td>Delivered</td></tr><tr><td>My Girl<br>HarmoniX Band Medan</td><td>Processing</td></tr></tbody></table>');
            const matches = await findReleaseStatuses(page, [{ key: '4499', title: 'First Creek Road', artist: 'Randall Ray Coulter' }, { key: '4416', title: 'My Girl', artist: 'HarmoniX Band Medan' }]);
            expect(matches['4499']).toMatchObject({ found: true, status: 'delivery' });
            expect(matches['4416']).toMatchObject({ found: false, error: expect.stringContaining('SOUNDON_STATUS_UNCONFIRMED') });
        } finally { await browser.close(); }
    }, 10000);
    it('reports an unrecognized status instead of saying a matching release is absent', async () => {
        const browser = await chromium.launch({ headless: true, executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE });
        try {
            const page = await browser.newPage();
            await page.setContent('<table><tbody><tr><td>Love Me Too Late<br>Nexvira</td><td>New Status</td></tr></tbody></table>');
            const matches = await findReleaseStatuses(page, [{ key: '4070', title: 'Love Me Too Late', artist: 'Nexvira' }]);
            expect(matches['4070']).toMatchObject({ found: false, error: expect.stringContaining('SOUNDON_STATUS_UNCONFIRMED') });
        } finally { await browser.close(); }
    }, 10000);
    it('falls back to artist and selects the exact title and artist among unrelated results', async () => {
        const browser = await chromium.launch({ headless: true, executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE });
        try {
            const page = await browser.newPage();
            await page.setContent(`<input placeholder="Find release by album name or artist name">
                <table><thead><tr><th>Title</th><th>Status</th></tr></thead><tbody></tbody></table>
                <script>document.querySelector('input').addEventListener('input', e => {
                    const query = e.target.value.toLowerCase();
                    setTimeout(() => { document.querySelector('tbody').innerHTML = query === 'nexvira'
                        ? '<tr><td>Click<br>Nexvira</td><td>Delivered</td></tr><tr><td>Love Me Too Late<br>Other Artist</td><td>Live</td></tr><tr><td>Love Me Too Late<br>Nexvira</td><td>Under Review</td></tr>'
                        : '<tr><td class="semi-empty">No results</td></tr>'; }, 100);
                });</script>`);
            const matches = await findReleaseStatuses(page, [{ key: '4070', title: 'Love Me Too Late', artist: 'Nexvira' }]);
            expect(matches['4070']?.status).toBe('under_review');
            expect(await page.locator('input').inputValue()).toBe('Nexvira');
        } finally { await browser.close(); }
    }, 20000);

    it('recognizes the matching title and artist in the third row', async () => {
        const browser = await chromium.launch({ headless: true, executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE });
        try {
            const page = await browser.newPage();
            await page.setContent(`<table><tbody><tr><td>Another</td><td>Live</td></tr><tr><td>Other</td><td>Live</td></tr>
                <tr><td>Kekasih di Balik Bayang<br>Naraya Project</td><td>Under Review</td></tr></tbody></table>`);
            const matches = await findReleaseStatuses(page, [{ key: '4209', title: 'Kekasih di Balik Bayang', artist: 'Naraya Project' }]);
            expect(matches['4209']?.status).toBe('under_review');
        } finally { await browser.close(); }
    }, 10000);
    it("waits for delayed SoundOn search results and recognizes the delivered release", async () => {
        const browser = await chromium.launch({ headless: true, executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE });
        try {
            const page = await browser.newPage();
            await page.setContent(`
                <input placeholder="Find release by album name or artist name">
                <table><thead><tr><th>Title</th><th>Release Status</th></tr></thead><tbody></tbody></table>
                <script>
                document.querySelector('input').addEventListener('input', () => {
                    setTimeout(() => { document.querySelector('tbody').innerHTML = '<tr><td>Broken Porch Wood<br>Rankin Dale Whitsett</td><td>Delivered</td></tr>'; }, 2500);
                });
                </script>`);
            const matches = await findReleaseStatuses(page, [{ key: '4166', title: 'Broken Porch Wood', artist: 'Rankin Dale Whitsett' }]);
            expect(matches['4166']?.status).toBe('delivery');
        } finally { await browser.close(); }
    }, 20000);

    it("finds a unique title when SoundOn renders nested row and card wrappers", async () => {
        const browser = await chromium.launch({ headless: true, executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE });
        try {
            const page = await browser.newPage();
            await page.route("http://soundon.test/**", (route) => route.fulfill({ body: "" }));
            await page.goto("http://soundon.test/");
            await page.setContent(`
                <div class="release-card" role="row">
                    <table><tbody><tr>
                        <td><a href="/library/release/123">Meski Jauh Kau Tetap Di Hati</a></td>
                        <td>Inonok feat. Another Artist</td>
                        <td>Under Review</td>
                    </tr></tbody></table>
                </div>
            `);

            const matches = await findReleaseStatuses(page, [{
                key: "release-123",
                title: "Meski Jauh Kau Tetap Di Hati",
                artist: "Inonok",
            }]);

            expect(matches["release-123"]?.status).toBe("under_review");
            expect(matches["release-123"]?.release_url).toBe("http://soundon.test/library/release/123");
        } finally {
            await browser.close();
        }
    });
});

describe("duplicate gate uses the SoundOn search API", () => {
    const albumsFor = (titles: string[]) => titles.map((title, index) => ({ albumId: `id-${index}`, title, artistList: ["HDX Soundworks"] }));
    const fakePage = (pages: Array<{ total: number; albumList: unknown[] }>, requests: unknown[] = []) => ({
        url: () => "https://www.soundon.global/library/list",
        request: {
            post: async (_url: string, options: { data: { offset: number } }) => {
                requests.push(options.data.offset);
                const body = pages[options.data.offset / 20] ?? { total: 0, albumList: [] };
                return { ok: () => true, status: () => 200, json: async () => body };
            },
        },
    }) as never;

    it("finds an exact title by artist without touching the table", async () => {
        const page = fakePage([{ total: 2, albumList: albumsFor(["Other Song", "Dancing Through The Struggle"]) }]);
        const result = await findReleaseStatuses(page, [{ key: "1", title: "Dancing Through The Struggle", artist: "HDX Soundworks" }], true);
        expect(result["1"]).toMatchObject({ found: true, release_id: "id-1", status: null });
    });

    it("reports no match when the exact title is absent", async () => {
        const page = fakePage([{ total: 1, albumList: albumsFor(["Struggle"]) }]);
        const result = await findReleaseStatuses(page, [{ key: "1", title: "Dancing Through The Struggle", artist: "HDX Soundworks" }], true);
        expect(result["1"]).toBeUndefined();
    });

    it("fails closed when the artist has more albums than the API can list", async () => {
        const full = { total: 118, albumList: albumsFor(Array.from({ length: 20 }, (_, i) => `Song ${i}`)) };
        const page = fakePage([full, full, full]);
        await expect(findReleaseStatuses(page, [{ key: "1", title: "Dancing Through The Struggle", artist: "HDX Soundworks" }], true))
            .rejects.toThrow("SOUNDON_SEARCH_UNCONFIRMED");
    });

    it("falls back to the title query when the artist has more than 60 albums", async () => {
        const full = { total: 118, albumList: albumsFor(Array.from({ length: 20 }, (_, i) => `Song ${i}`)) };
        const small = { total: 1, albumList: albumsFor(["Other Song"]) };
        const page = {
            url: () => "https://www.soundon.global/library/list",
            request: {
                post: async (_url: string, options: { data: { queries: Array<{ queryFields: number[] }> } }) => {
                    const body = options.data.queries[0]!.queryFields[0] === 2 ? full : small;
                    return { ok: () => true, status: () => 200, json: async () => body };
                },
            },
        } as never;
        const result = await findReleaseStatuses(page, [{ key: "1", title: "Dancing Through The Struggle", artist: "HDX Soundworks" }], true);
        expect(result["1"]).toBeUndefined();
    });
});
