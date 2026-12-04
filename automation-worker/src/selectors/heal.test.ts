import { describe, expect, it } from "vitest";
import { rankCandidates } from "./heal.js";

const controls = [
    { role: "button", name: "Upload Release" },
    { role: "button", name: "Upload" },
    { role: "button", name: "Submit Release" },
    { role: "button", name: "Reject Release" },
    { role: "link", name: "Settings" },
    { role: "button", name: "Upload Release" },
];

describe("rankCandidates", () => {
    it("ranks the closest visible control first and drops duplicates", () => {
        const ranked = rankCandidates(controls, ["upload", "release"], "upload_release_button");
        expect(ranked[0]).toEqual({ role: "button", name: "Upload Release", score: 1 });
        expect(ranked.filter((candidate) => candidate.name === "Upload Release")).toHaveLength(1);
    });

    it("never proposes submit, publish, or distribute controls", () => {
        const ranked = rankCandidates(controls, ["submit", "release"], "upload_release_button");
        expect(ranked.some((candidate) => /submit/i.test(candidate.name))).toBe(false);
    });

    it("proposes reject controls only for reject steps", () => {
        expect(rankCandidates(controls, ["reject", "release"], "upload_release_button").some((c) => /reject/i.test(c.name))).toBe(false);
        expect(rankCandidates(controls, ["reject", "release"], "reject_release_button").some((c) => /reject/i.test(c.name))).toBe(true);
    });

    it("requires at least half of the expected words", () => {
        expect(rankCandidates(controls, ["invoice", "archive"], "x")).toEqual([]);
        expect(rankCandidates(controls, [], "x")).toEqual([]);
    });
});
