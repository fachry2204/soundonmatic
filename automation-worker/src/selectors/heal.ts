import type { Page } from "playwright";

export type Control = { role: string; name: string };
export type Candidate = { role: string; name: string; score: number };

/** Controls that must never be proposed as a replacement, whatever the step is. */
const NEVER_PROPOSE = /submit|publish|distribute|release now|send for review|delete|hapus|logout|sign out|keluar/i;
const REJECT_WORDS = /reject|tolak/i;

/**
 * Ranks visible controls against the words a person would look for at the failed step.
 * Read-only: it only orders names, it never clicks. A candidate needs at least half of the words.
 */
export function rankCandidates(controls: Control[], expected: string[], step: string): Candidate[] {
    const wanted = expected.map((word) => word.toLowerCase()).filter(Boolean);
    if (wanted.length === 0) return [];
    // Reject steps legitimately use reject controls; every other step must not propose them.
    const allowReject = /reject/i.test(step);
    const seen = new Set<string>();
    const ranked: Candidate[] = [];
    for (const control of controls) {
        const name = control.name.replace(/\s+/g, " ").trim();
        if (!name || seen.has(name) || NEVER_PROPOSE.test(name)) continue;
        if (!allowReject && REJECT_WORDS.test(name)) continue;
        seen.add(name);
        const tokens = new Set(name.toLowerCase().split(/[^a-z0-9]+/).filter(Boolean));
        const hits = wanted.filter((word) => tokens.has(word)).length;
        const score = Math.round((hits / wanted.length) * 100) / 100;
        if (score >= 0.5) ranked.push({ role: control.role, name, score });
    }

    return ranked.sort((a, b) => b.score - a.score || a.name.length - b.name.length).slice(0, 5);
}

/** Visible buttons, links, and tabs on the page, read without interacting with them. */
export async function collectControls(page: Page): Promise<Control[]> {
    return page.locator('button, a, [role="button"], [role="link"], [role="tab"]').evaluateAll((elements: any[]) =>
        elements
            .filter((element) => {
                const box = element.getBoundingClientRect();
                const style = getComputedStyle(element);
                return box.width > 0 && box.height > 0 && style.visibility !== "hidden" && style.display !== "none";
            })
            .map((element) => ({
                role: element.getAttribute("role") || (element.tagName === "A" ? "link" : "button"),
                name: (element.getAttribute("aria-label") || element.textContent || "").replace(/\s+/g, " ").trim(),
            }))
            .filter((control) => control.name.length > 0)
            .slice(0, 200),
    );
}
