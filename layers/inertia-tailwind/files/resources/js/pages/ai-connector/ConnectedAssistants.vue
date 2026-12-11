<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { nextTick, ref, useId } from 'vue';

import {
    block,
    index,
    revoke,
    revokeClient,
    switchOff,
    switchOn,
    unblock,
} from '@/actions/App/Infrastructure/Http/Controllers/AiConnector/ConnectedAssistantsController';
import StatusMessage from '@/components/sign-in/StatusMessage.vue';
import { useTranslations } from '@/composables/useTranslations';
import AuthenticatedLayout from '@/layouts/AuthenticatedLayout.vue';

interface Connection {
    key: string;
    clientId: string;
    clientName: string;
    clientUrl: string | null;
    userId: number;
    userName: string;
    level: 'read' | 'propose';
    blocked: boolean;
    connectedAt: string;
    lastUsedAt: string | null;
}

interface BlockedUser {
    id: number;
    name: string;
}

/** What a person has to confirm before it happens: the three actions that cut somebody off. */
type Pending = { action: 'revoke'; connection: Connection } | { action: 'revokeClient'; connection: Connection } | { action: 'switchOff' };

defineProps<{
    connectorOn: boolean;
    connectorUrl: string;
    isAdmin: boolean;
    everybody: boolean;
    connections: Connection[];
    blockedUsers: BlockedUser[];
    blockableUsers: BlockedUser[];
    status?: string | null;
    warning?: string | null;
}>();

defineOptions({ layout: AuthenticatedLayout });

const { t } = useTranslations();

const pending = ref<Pending | null>(null);
const userToBlock = ref('');
const confirmation = ref<HTMLElement | null>(null);
const headingId = useId();

const buttonClass =
    'inline-flex h-9 items-center rounded-md border border-border px-3 text-sm font-medium hover:bg-accent focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:outline-none';
const dangerClass = `${buttonClass} border-destructive text-destructive`;

async function ask(action: Pending): Promise<void> {
    pending.value = action;
    await nextTick();
    confirmation.value?.focus();
}

function cancel(): void {
    pending.value = null;
}

function headingKey(action: Pending): string {
    return { revoke: 'revoke_heading', revokeClient: 'revoke_client_heading', switchOff: 'switch_off_heading' }[action.action];
}

function descriptionKey(action: Pending): string {
    return { revoke: 'revoke_description', revokeClient: 'revoke_client_description', switchOff: 'switch_off_description' }[action.action];
}

function confirm(): void {
    const action = pending.value;

    if (action === null) {
        return;
    }

    const options = { preserveScroll: true, onFinish: () => (pending.value = null) };

    if (action.action === 'revoke') {
        router.delete(revoke.url({ userId: action.connection.userId, clientId: action.connection.clientId }), options);
    } else if (action.action === 'revokeClient') {
        router.delete(revokeClient.url({ clientId: action.connection.clientId }), options);
    } else {
        router.delete(switchOff.url(), options);
    }
}

function turnOn(): void {
    router.put(switchOn.url(), {}, { preserveScroll: true });
}

function toggleBlock(userId: number, blocked: boolean): void {
    if (blocked) {
        router.delete(unblock.url({ userId }), { preserveScroll: true });
    } else {
        router.put(block.url({ userId }), {}, { preserveScroll: true });
    }
}

function blockChosen(): void {
    if (userToBlock.value === '') {
        return;
    }

    router.put(block.url({ userId: Number(userToBlock.value) }), {}, { preserveScroll: true, onSuccess: () => (userToBlock.value = '') });
}

function showEverybody(event: Event): void {
    const checked = (event.target as HTMLInputElement).checked;

    router.get(index.url(), checked ? { everybody: 1 } : {}, { preserveScroll: true, preserveState: true, replace: true });
}
</script>

<template>
    <Head :title="t('ai-connector.page.title')" />

    <div>
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">{{ t('ai-connector.page.title') }}</h1>
                <p class="mt-1 text-sm text-muted-foreground">{{ t('ai-connector.page.description') }}</p>
            </div>
            <div v-if="isAdmin">
                <button v-if="connectorOn" type="button" :class="dangerClass" @click="ask({ action: 'switchOff' })">
                    {{ t('ai-connector.page.switch_off') }}
                </button>
                <button v-else type="button" :class="buttonClass" @click="turnOn">{{ t('ai-connector.page.switch_on') }}</button>
            </div>
        </div>

        <p class="mt-4 text-sm font-medium" :class="connectorOn ? 'text-foreground' : 'text-destructive'" data-testid="connector-state">
            {{ t(connectorOn ? 'ai-connector.page.state_on' : 'ai-connector.page.state_off') }}
        </p>

        <StatusMessage v-if="status" class="mt-4">{{ status }}</StatusMessage>
        <StatusMessage v-if="warning" class="mt-4">{{ warning }}</StatusMessage>

        <section
            v-if="pending"
            ref="confirmation"
            role="alertdialog"
            tabindex="-1"
            :aria-labelledby="headingId"
            class="mt-4 rounded-md border border-destructive p-4 focus-visible:outline-none"
            @keydown.esc="cancel"
        >
            <h2 :id="headingId" class="text-base font-semibold">{{ t(`ai-connector.page.${headingKey(pending)}`) }}</h2>
            <p class="mt-1 text-sm text-muted-foreground">{{ t(`ai-connector.page.${descriptionKey(pending)}`) }}</p>
            <div class="mt-3 flex gap-2">
                <button type="button" :class="dangerClass" data-testid="confirm" @click="confirm">{{ t('ai-connector.page.confirm') }}</button>
                <button type="button" :class="buttonClass" @click="cancel">{{ t('ai-connector.page.cancel') }}</button>
            </div>
        </section>

        <label v-if="isAdmin" class="mt-6 flex items-center gap-2 text-sm">
            <input type="checkbox" name="everybody" :checked="everybody" class="size-4" @change="showEverybody" />
            {{ t('ai-connector.page.everybody') }}
        </label>

        <p class="mt-6 text-sm" data-testid="connector-address">{{ t('ai-connector.page.connector_address', { url: connectorUrl }) }}</p>

        <div v-if="connections.length === 0" class="mt-6 rounded-md border border-border p-6" data-testid="empty">
            <h2 class="text-base font-semibold">{{ t('ai-connector.page.empty_heading') }}</h2>
            <p class="mt-1 text-sm text-muted-foreground">{{ t('ai-connector.page.empty_description', { url: connectorUrl }) }}</p>
        </div>

        <div v-else class="mt-4 overflow-x-auto">
            <table class="w-full text-left text-sm">
                <caption class="sr-only">
                    {{
                        t('ai-connector.page.title')
                    }}
                </caption>
                <thead>
                    <tr class="border-b border-border">
                        <th scope="col" class="py-2 pr-4 font-medium">{{ t('ai-connector.page.client') }}</th>
                        <th v-if="isAdmin" scope="col" class="py-2 pr-4 font-medium">{{ t('ai-connector.page.user') }}</th>
                        <th scope="col" class="py-2 pr-4 font-medium">{{ t('ai-connector.page.level') }}</th>
                        <th scope="col" class="py-2 pr-4 font-medium">{{ t('ai-connector.page.connected_at') }}</th>
                        <th scope="col" class="py-2 pr-4 font-medium">{{ t('ai-connector.page.last_used_at') }}</th>
                        <th scope="col" class="py-2 font-medium">
                            <span class="sr-only">{{ t('ai-connector.page.actions') }}</span>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="connection in connections" :key="connection.key" class="border-b border-border align-top" data-testid="connection">
                        <td class="py-3 pr-4">
                            <span class="block font-medium">{{ connection.clientName }}</span>
                            <span v-if="connection.clientUrl" class="block break-all text-muted-foreground">{{ connection.clientUrl }}</span>
                        </td>
                        <td v-if="isAdmin" class="py-3 pr-4">
                            {{ connection.userName }}
                            <span v-if="connection.blocked" class="ml-1 rounded-sm border border-destructive px-1.5 py-0.5 text-xs text-destructive">
                                {{ t('ai-connector.page.blocked') }}
                            </span>
                        </td>
                        <td class="py-3 pr-4">{{ t(`ai-connector.levels.${connection.level}`) }}</td>
                        <td class="py-3 pr-4">{{ connection.connectedAt }}</td>
                        <td class="py-3 pr-4">{{ connection.lastUsedAt ?? t('ai-connector.page.never') }}</td>
                        <td class="py-3">
                            <div class="flex flex-wrap gap-2">
                                <button type="button" :class="dangerClass" data-action="revoke" @click="ask({ action: 'revoke', connection })">
                                    {{ t('ai-connector.page.revoke') }}
                                </button>
                                <template v-if="isAdmin">
                                    <button
                                        type="button"
                                        :class="dangerClass"
                                        data-action="revoke-client"
                                        @click="ask({ action: 'revokeClient', connection })"
                                    >
                                        {{ t('ai-connector.page.revoke_client') }}
                                    </button>
                                    <button
                                        type="button"
                                        :class="buttonClass"
                                        data-action="block"
                                        @click="toggleBlock(connection.userId, connection.blocked)"
                                    >
                                        {{ t(connection.blocked ? 'ai-connector.page.unblock_user' : 'ai-connector.page.block_user') }}
                                    </button>
                                </template>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <section v-if="isAdmin && blockableUsers.length > 0" class="mt-8" data-testid="block-user">
            <h2 class="text-base font-semibold">{{ t('ai-connector.page.block_a_user') }}</h2>
            <div class="mt-2 flex flex-wrap items-center gap-2">
                <label for="user-to-block" class="sr-only">{{ t('ai-connector.page.user') }}</label>
                <select
                    id="user-to-block"
                    v-model="userToBlock"
                    class="h-9 rounded-md border border-border bg-background px-3 text-sm focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                >
                    <option value="">{{ t('ai-connector.page.choose_user') }}</option>
                    <option v-for="candidate in blockableUsers" :key="candidate.id" :value="String(candidate.id)">{{ candidate.name }}</option>
                </select>
                <button type="button" :class="buttonClass" :disabled="userToBlock === ''" data-action="block-chosen" @click="blockChosen">
                    {{ t('ai-connector.page.block_user') }}
                </button>
            </div>
        </section>

        <section v-if="isAdmin && blockedUsers.length > 0" class="mt-8" data-testid="blocked-users">
            <h2 class="text-base font-semibold">{{ t('ai-connector.page.blocked_users') }}</h2>
            <ul class="mt-2 divide-y divide-border border-y border-border">
                <li v-for="blocked in blockedUsers" :key="blocked.id" class="flex items-center justify-between gap-4 py-2 text-sm">
                    {{ blocked.name }}
                    <button type="button" :class="buttonClass" data-action="unblock" @click="toggleBlock(blocked.id, true)">
                        {{ t('ai-connector.page.unblock_user') }}
                    </button>
                </li>
            </ul>
        </section>
    </div>
</template>
