// @vitest-environment happy-dom

import { router } from '@inertiajs/vue3';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { nextTick } from 'vue';

import {
    block,
    index,
    revoke,
    revokeClient,
    switchOff,
    switchOn,
    unblock,
} from '@/actions/App/Infrastructure/Http/Controllers/AiConnector/ConnectedAssistantsController';
import { mountPage, type MountedPage } from '@/test/mountPage';

import ConnectedAssistants from './ConnectedAssistants.vue';

let page: MountedPage | undefined;

afterEach(() => {
    page?.unmount();
    page = undefined;
    vi.restoreAllMocks();
});

const connection = {
    key: '7:client-1',
    clientId: 'client-1',
    clientName: 'Claude',
    clientUrl: 'https://claude.ai',
    userId: 7,
    userName: 'Jana Nováková',
    level: 'propose',
    blocked: false,
    connectedAt: '2026-11-30 09:00',
    lastUsedAt: null,
};

const props = {
    connectorOn: true,
    connectorUrl: 'https://app.test/mcp',
    isAdmin: true,
    everybody: false,
    connections: [connection],
    blockedUsers: [],
    blockableUsers: [],
};

async function click(selector: string): Promise<void> {
    const element = page?.container.querySelector<HTMLElement>(selector);

    if (!element) {
        throw new Error(`Nothing matches ${selector}.`);
    }

    element.click();
    await nextTick();
}

describe('ai-connector/ConnectedAssistants', () => {
    it('lists the connection with its level and the texts as keys', async () => {
        page = await mountPage(ConnectedAssistants, props, index.url());

        const row = page.container.querySelector('[data-testid="connection"]');

        expect(row?.textContent).toContain('Claude');
        expect(row?.textContent).toContain('https://claude.ai');
        expect(row?.textContent).toContain('ai-connector.levels.propose');
        expect(row?.textContent).toContain('ai-connector.page.never');
        expect(page.container.querySelectorAll('h1')).toHaveLength(1);
        expect(page.container.querySelector('[data-testid="connection"]')?.tagName).toBe('LI');
    });

    it('says that nothing is connected and names the connector address', async () => {
        page = await mountPage(ConnectedAssistants, { ...props, connections: [] }, index.url());

        expect(page.container.querySelector('[data-testid="empty"]')).not.toBeNull();
        expect(page.container.querySelector('[data-testid="connection"]')).toBeNull();
    });

    it('asks before it disconnects and then deletes the connection of that user and assistant', async () => {
        const del = vi.spyOn(router, 'delete').mockImplementation(() => {});
        page = await mountPage(ConnectedAssistants, props, index.url());

        await click('[data-action="revoke"]');

        expect(del).not.toHaveBeenCalled();
        expect(page.container.querySelector('dialog')?.textContent).toContain('ai-connector.page.revoke_heading');

        await click('[data-testid="confirm"]');

        expect(del).toHaveBeenCalledTimes(1);
        expect(del.mock.calls[0][0]).toBe(revoke.url({ userId: 7, clientId: 'client-1' }));
    });

    it('does not disconnect when the question is cancelled', async () => {
        const del = vi.spyOn(router, 'delete').mockImplementation(() => {});
        page = await mountPage(ConnectedAssistants, props, index.url());

        await click('[data-action="revoke"]');
        await click('[data-testid="cancel"]');

        expect(page.container.querySelector('dialog')).toBeNull();
        expect(del).not.toHaveBeenCalled();
    });

    it('lets an admin disconnect an assistant for every user, after asking', async () => {
        const del = vi.spyOn(router, 'delete').mockImplementation(() => {});
        page = await mountPage(ConnectedAssistants, props, index.url());

        await click('[data-action="revoke-client"]');
        await click('[data-testid="confirm"]');

        expect(del.mock.calls[0][0]).toBe(revokeClient.url({ clientId: 'client-1' }));
    });

    it('blocks a user from their row and unblocks a blocked one', async () => {
        const put = vi.spyOn(router, 'put').mockImplementation(() => {});
        const del = vi.spyOn(router, 'delete').mockImplementation(() => {});
        page = await mountPage(ConnectedAssistants, props, index.url());

        await click('[data-action="block"]');
        expect(put.mock.calls[0][0]).toBe(block.url({ userId: 7 }));
        page.unmount();

        page = await mountPage(ConnectedAssistants, { ...props, connections: [{ ...connection, blocked: true }] }, index.url());
        await click('[data-action="block"]');
        expect(del.mock.calls[0][0]).toBe(unblock.url({ userId: 7 }));
    });

    it('lists a blocked user who has no connection left, with a way to unblock them', async () => {
        const del = vi.spyOn(router, 'delete').mockImplementation(() => {});
        page = await mountPage(ConnectedAssistants, { ...props, connections: [], blockedUsers: [{ id: 9, name: 'Petr Novák' }] }, index.url());

        expect(page.container.querySelector('[data-testid="blocked-users"]')?.textContent).toContain('Petr Novák');

        await click('[data-testid="blocked-users"] [data-action="unblock"]');

        expect(del.mock.calls[0][0]).toBe(unblock.url({ userId: 9 }));
    });

    it('names the connector address whether or not anything is connected', async () => {
        page = await mountPage(ConnectedAssistants, props, index.url());
        expect(page.container.querySelector('[data-testid="connector-address"]')).not.toBeNull();
        expect(page.container.querySelector('[data-testid="empty"]')).toBeNull();
        page.unmount();

        page = await mountPage(ConnectedAssistants, { ...props, connections: [] }, index.url());
        expect(page.container.querySelector('[data-testid="connector-address"]')).not.toBeNull();
        expect(page.container.querySelector('[data-testid="empty"]')).not.toBeNull();
    });

    it('blocks a user chosen from the list, who needs no connection', async () => {
        const put = vi.spyOn(router, 'put').mockImplementation(() => {});
        page = await mountPage(
            ConnectedAssistants,
            {
                ...props,
                connections: [],
                blockableUsers: [
                    { id: 5, name: 'Eva Dvořáková' },
                    { id: 6, name: 'Karel Malý' },
                ],
            },
            index.url(),
        );

        const button = page.container.querySelector<HTMLButtonElement>('[data-action="block-chosen"]');
        expect(button?.disabled).toBe(true);

        const select = page.container.querySelector<HTMLSelectElement>('#user-to-block');
        select!.value = '6';
        select!.dispatchEvent(new Event('change', { bubbles: true }));
        await nextTick();
        expect(button?.disabled).toBe(false);

        button?.click();
        await nextTick();

        expect(put).toHaveBeenCalledTimes(1);
        expect(put.mock.calls[0][0]).toBe(block.url({ userId: 6 }));
    });

    it('offers no user to block to a person who is not an admin', async () => {
        page = await mountPage(ConnectedAssistants, { ...props, isAdmin: false, blockableUsers: [{ id: 5, name: 'Eva' }] }, index.url());

        expect(page.container.querySelector('[data-testid="block-user"]')).toBeNull();
    });

    it('switches the connector off after asking and on at once', async () => {
        const del = vi.spyOn(router, 'delete').mockImplementation(() => {});
        const put = vi.spyOn(router, 'put').mockImplementation(() => {});
        page = await mountPage(ConnectedAssistants, props, index.url());

        await click('[data-action="switch-off"]');
        expect(page.container.querySelector('dialog')?.textContent).toContain('ai-connector.page.switch_off_heading');
        await click('[data-testid="confirm"]');
        expect(del.mock.calls[0][0]).toBe(switchOff.url());
        page.unmount();

        page = await mountPage(ConnectedAssistants, { ...props, connectorOn: false }, index.url());
        expect(page.container.querySelector('[data-testid="connector-state"]')?.textContent?.trim()).toBe('ai-connector.page.state_off');
        await click('[data-action="switch-on"]');
        expect(put.mock.calls[0][0]).toBe(switchOn.url());
    });

    it("asks the server for everybody's connections with the checkbox", async () => {
        const get = vi.spyOn(router, 'get').mockImplementation(() => {});
        page = await mountPage(ConnectedAssistants, props, index.url());

        const checkbox = page.container.querySelector<HTMLInputElement>('input[name="everybody"]');
        checkbox?.click();
        await nextTick();

        expect(get).toHaveBeenCalledTimes(1);
        expect(get.mock.calls[0][0]).toBe(index.url());
        expect(get.mock.calls[0][1]).toEqual({ everybody: 1 });
    });

    it('shows a person who is not an admin only their own connections and no admin control', async () => {
        page = await mountPage(ConnectedAssistants, { ...props, isAdmin: false }, index.url());

        expect(page.container.querySelector('input[name="everybody"]')).toBeNull();
        expect(page.container.querySelector('[data-action="revoke-client"]')).toBeNull();
        expect(page.container.querySelector('[data-action="block"]')).toBeNull();
        expect(page.container.querySelector('[data-action="revoke"]')).not.toBeNull();
        expect(page.container.querySelector('[data-action="switch-off"], [data-action="switch-on"]')).toBeNull();
    });

    it('shows the status and the warning of the last action', async () => {
        page = await mountPage(ConnectedAssistants, { ...props, status: 'Done.', warning: 'Gone.' }, index.url());

        expect(page.container.querySelector('[data-testid="status"]')?.textContent?.trim()).toBe('Done.');
        expect(page.container.querySelector('[data-testid="warning"]')?.textContent?.trim()).toBe('Gone.');
        expect(page.container.querySelector('[data-testid="status"]')?.getAttribute('role')).toBe('status');
        expect(page.container.querySelector('[data-testid="warning"]')?.getAttribute('role')).toBe('alert');
    });
});
