import { describe, expect, it } from "vitest";
import { extractRelease, normalizePrimaryArtists, preReleaseValue } from "./extract.js";
import { chromium } from 'playwright';
import type { Registry } from '../selectors/registry.js';
import { contributorEntries } from '../soundon/draft-driver.js';

describe('Soundfresh credit row extraction', () => {
    it.each([true, false])('preserves multiple production and author rows (explicit roles: %s)', async explicitRoles => {
        const browser = await chromium.launch({ headless: true, executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE });
        try {
            const page = await browser.newPage();
            await page.setContent(`<main><h2 class="fw-bold">Test release</h2><div class="accordion-item"><table>
                <tr><td>Production / Engineering</td><td><div>Okhez${explicitRoles ? ' (Producer)' : ''}</div><div>Mukhlis Pamungkas${explicitRoles ? ' (Mixing Engineer)' : ''}</div></td></tr>
                <tr><td>Author</td><td><div>Okhez (Composer)</div><div>Mukhlis Pamungkas (Lyricist)</div></td></tr>
                </table></div></main>`);
            const metadata = await extractRelease(page, { soundfresh: { configured: false } } as Registry);
            const track = (metadata.tracks as Array<Record<string, unknown>>)[0]!;
            expect(track.production_contributors).toBe(explicitRoles ? 'Okhez (Producer)\nMukhlis Pamungkas (Mixing Engineer)' : 'Okhez\nMukhlis Pamungkas');
            expect(contributorEntries(track.production_contributors, 'Producer')).toEqual([
                { name: 'Okhez', role: 'Producer' }, { name: 'Mukhlis Pamungkas', role: explicitRoles ? 'Mixing Engineer' : 'Producer' },
            ]);
            expect(track.songwriters).toBe('Okhez (Composer)\nMukhlis Pamungkas (Lyricist)');
        } finally { await browser.close(); }
    });
});

describe("normalizePrimaryArtists", () => {
    it("preserves separate Soundfresh artist rows", () => {
        expect(normalizePrimaryArtists("MARCIANO\nBLEK\nT3ZNO"))
            .toBe("MARCIANO, BLEK, T3ZNO");
    });
});

describe("preReleaseValue", () => {
    it("recognizes Soundfresh label punctuation and capitalization variants", () => {
        expect(preReleaseValue({
            "TikTok and YouTube Music Pre release date": "September 20, 2026",
        })).toBe("September 20, 2026");
    });
});
