// Remembers the most recent SoundOn form steps per page so a failed draft
// request can report where the automation stopped. Stored in a WeakMap so the
// history is released together with the page.
const history = new WeakMap();
const maxSteps = 8;
const maxStepLength = 160;
export function markStep(page, step) {
    const label = step.replace(/\s+/g, " ").trim().slice(0, maxStepLength);
    if (!label)
        return;
    const steps = history.get(page) ?? [];
    steps.push(label);
    if (steps.length > maxSteps)
        steps.splice(0, steps.length - maxSteps);
    history.set(page, steps);
}
export function currentStep(page) {
    const steps = history.get(page);
    return steps?.length ? steps[steps.length - 1] ?? null : null;
}
export function recentSteps(page) {
    return [...(history.get(page) ?? [])];
}
