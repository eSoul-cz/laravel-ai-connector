// @vitest-environment happy-dom

import { router } from '@inertiajs/vue3';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { nextTick } from 'vue';

import AuthenticatedLayout from '@/layouts/AuthenticatedLayout.vue';
import { mountPage, type MountedPage } from '@/test/mountPage';

let page: MountedPage | undefined;

afterEach(() => {
    page?.unmount();
    page = undefined;
    document.body.querySelectorAll('[role="menu"]').forEach((menu) => menu.remove());
    vi.restoreAllMocks();
});

const user = { id: 1, name: 'Eva Nováková', email: 'eva@example.com', is_admin: true };
const entry = { label: 'Connected assistants', url: '/connected-assistants' };

/** Opens the account menu the way the menu button pattern says (Enter on the button); the design system's menu renders its items into the body. */
async function openMenu(container: HTMLElement): Promise<string[]> {
    container
        .querySelector<HTMLButtonElement>('button[aria-haspopup="menu"]')
        ?.dispatchEvent(new KeyboardEvent('keydown', { bubbles: true, cancelable: true, key: 'Enter' }));
    await nextTick();
    await nextTick();

    return Array.from(document.body.querySelectorAll('[role="menuitem"]')).map((item) => item.textContent?.trim() ?? '');
}

describe('account menu entry of the AI connector', () => {
    it('is listed before the sign-out entry for a person who may open the page', async () => {
        page = await mountPage(AuthenticatedLayout, { auth: { user }, aiConnector: entry });

        const items = await openMenu(page.container);

        expect(items).toEqual(['sign-in.layout.change_password', 'Connected assistants', 'sign-in.layout.sign_out']);
    });

    it('is not listed for a person who may not', async () => {
        page = await mountPage(AuthenticatedLayout, { auth: { user: { ...user, is_admin: false } }, aiConnector: null });

        const items = await openMenu(page.container);

        expect(items).toEqual(['sign-in.layout.change_password', 'sign-in.layout.sign_out']);
    });

    it('opens the page of the connector when it is chosen', async () => {
        const visit = vi.spyOn(router, 'visit').mockImplementation(() => {});
        page = await mountPage(AuthenticatedLayout, { auth: { user }, aiConnector: entry });

        await openMenu(page.container);
        Array.from(document.body.querySelectorAll<HTMLElement>('[role="menuitem"]'))
            .find((item) => item.textContent?.trim() === 'Connected assistants')
            ?.click();

        expect(visit).toHaveBeenCalledWith('/connected-assistants');
    });
});
