import { describe, expect, it } from 'vitest';
import type { Page } from 'playwright';
import { currentStep, markStep, recentSteps } from './step-tracker.js';

const pageKey = () => ({}) as Page;

describe('SoundOn step tracker', () => {
    it('reports the most recent step for a page', () => {
        const page = pageKey();
        markStep(page, 'field:Title');
        markStep(page, 'field:Genre');
        expect(currentStep(page)).toBe('field:Genre');
    });

    it('keeps only the latest steps and normalizes whitespace', () => {
        const page = pageKey();
        for (let i = 0; i < 12; i++) markStep(page, `step   ${i}`);
        const steps = recentSteps(page);
        expect(steps).toHaveLength(8);
        expect(steps[0]).toBe('step 4');
        expect(steps[7]).toBe('step 11');
    });

    it('ignores empty labels and returns null before any step', () => {
        const page = pageKey();
        expect(currentStep(page)).toBeNull();
        markStep(page, '   ');
        expect(currentStep(page)).toBeNull();
    });

    it('keeps histories separate between pages', () => {
        const first = pageKey();
        const second = pageKey();
        markStep(first, 'publisher');
        expect(currentStep(second)).toBeNull();
    });
});
