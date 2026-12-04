import { readFileSync } from "node:fs";
import path from "node:path";

export type SelectorOverride = { role: "button" | "link"; name: string };

/**
 * Approved replacements written by `php artisan selectors:review approve`. A missing or unreadable
 * file means no overrides, so the built-in selectors are used unchanged.
 */
export function selectorOverride(step: string): SelectorOverride | null {
    const file = process.env.SELECTOR_OVERRIDES_PATH ?? path.resolve(process.cwd(), "..", "storage", "app", "selector-overrides.json");
    try {
        const entry = (JSON.parse(readFileSync(file, "utf8")) as Record<string, any>)[step];
        if (!entry || (entry.role !== "button" && entry.role !== "link") || typeof entry.name !== "string" || !entry.name) return null;

        return { role: entry.role, name: entry.name };
    } catch {
        return null;
    }
}
