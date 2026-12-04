import type { Dialog, Locator, Page } from 'playwright';
import { selectorOverride } from '../selectors/overrides.js';

/** Split buttons have a primary action and a separate menu arrow. Never use
 * screen coordinates or click the arrow to review/verify a release. An approved
 * replacement from selectors:review is tried only after the built-in label. */
export function primaryReleaseAction(page: Page, label: 'Review Release' | 'Verify Release' | 'Upload Release'): Locator {
    const step = `${label.toLowerCase().replace(/\s+/g, '_')}_button`;
    const override = selectorOverride(step);
    const builtIn = page.getByRole('button', { name: label, exact: true })
        .or(page.getByRole('link', { name: label, exact: true }));
    const candidates = override ? builtIn.or(page.getByRole(override.role, { name: override.name, exact: true })) : builtIn;

    return candidates
        .and(page.locator(':not(.dropdown-toggle-split):not([data-bs-toggle="dropdown"]):not([data-toggle="dropdown"]):not([aria-haspopup="menu"])'))
        .filter({ visible: true }).first();
}

export async function clickReleaseAction(action: Locator): Promise<void> {
    const page = action.page();
    const confirm = async (dialog: Dialog) => {
        if (dialog.type() === 'confirm' || dialog.type() === 'alert') await dialog.accept();
        else await dialog.dismiss();
    };
    page.on('dialog', confirm);
    try { await action.click({ timeout: 20000 }); }
    finally { page.off('dialog', confirm); }
}
