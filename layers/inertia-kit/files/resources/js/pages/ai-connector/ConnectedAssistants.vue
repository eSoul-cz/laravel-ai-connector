<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { ref } from 'vue';

import {
    block,
    index,
    revoke,
    revokeClient,
    switchOff,
    switchOn,
    unblock,
} from '@/actions/App/Infrastructure/Http/Controllers/AiConnector/ConnectedAssistantsController';
import { useTranslations } from '@/composables/useTranslations';
import { AppAlert, AppButton, AppCard, AppCheckbox, AppDialog } from '@/design-system';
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

function showEverybody(checked: boolean): void {
    router.get(index.url(), checked ? { everybody: 1 } : {}, { preserveScroll: true, preserveState: true, replace: true });
}
</script>

<template>
    <Head :title="t('ai-connector.page.title')" />

    <div class="app-stack">
        <div class="app-cluster" data-align="start" data-justify="between">
            <div class="app-stack" data-gap="2xs">
                <h1>{{ t('ai-connector.page.title') }}</h1>
                <p>{{ t('ai-connector.page.description') }}</p>
            </div>
            <template v-if="isAdmin">
                <AppButton v-if="connectorOn" variant="danger" data-action="switch-off" @click="pending = { action: 'switchOff' }">
                    {{ t('ai-connector.page.switch_off') }}
                </AppButton>
                <AppButton v-else variant="secondary" data-action="switch-on" @click="turnOn">{{ t('ai-connector.page.switch_on') }}</AppButton>
            </template>
        </div>

        <AppAlert :tone="connectorOn ? 'success' : 'warning'" data-testid="connector-state">
            {{ t(connectorOn ? 'ai-connector.page.state_on' : 'ai-connector.page.state_off') }}
        </AppAlert>

        <AppAlert v-if="status" tone="success" data-testid="status">{{ status }}</AppAlert>
        <AppAlert v-if="warning" tone="warning" data-testid="warning">{{ warning }}</AppAlert>

        <AppDialog
            v-if="pending"
            :title="t(`ai-connector.page.${headingKey(pending)}`)"
            :close-label="t('ai-connector.page.cancel')"
            open
            @close="pending = null"
        >
            <p>{{ t(`ai-connector.page.${descriptionKey(pending)}`) }}</p>
            <template #footer>
                <div class="app-cluster" data-justify="end">
                    <AppButton variant="secondary" data-testid="cancel" @click="pending = null">{{ t('ai-connector.page.cancel') }}</AppButton>
                    <AppButton variant="danger" data-testid="confirm" @click="confirm">{{ t('ai-connector.page.confirm') }}</AppButton>
                </div>
            </template>
        </AppDialog>

        <AppCheckbox
            v-if="isAdmin"
            name="everybody"
            :model-value="everybody"
            :label="t('ai-connector.page.everybody')"
            @update:model-value="showEverybody"
        />

        <p data-testid="connector-address">{{ t('ai-connector.page.connector_address', { url: connectorUrl }) }}</p>

        <AppCard v-if="connections.length === 0" data-testid="empty">
            <template #heading>
                <h2>{{ t('ai-connector.page.empty_heading') }}</h2>
            </template>
            <p>{{ t('ai-connector.page.empty_description', { url: connectorUrl }) }}</p>
        </AppCard>

        <ul v-else class="app-stack" :aria-label="t('ai-connector.page.title')">
            <AppCard v-for="connection in connections" :key="connection.key" as="li" data-testid="connection">
                <template #heading>
                    <h2>{{ connection.clientName }}</h2>
                    <p v-if="connection.clientUrl">{{ connection.clientUrl }}</p>
                </template>

                <dl>
                    <template v-if="isAdmin">
                        <dt>{{ t('ai-connector.page.user') }}</dt>
                        <dd>
                            {{ connection.userName }}
                            <strong v-if="connection.blocked">{{ t('ai-connector.page.blocked') }}</strong>
                        </dd>
                    </template>
                    <dt>{{ t('ai-connector.page.level') }}</dt>
                    <dd>{{ t(`ai-connector.levels.${connection.level}`) }}</dd>
                    <dt>{{ t('ai-connector.page.connected_at') }}</dt>
                    <dd>{{ connection.connectedAt }}</dd>
                    <dt>{{ t('ai-connector.page.last_used_at') }}</dt>
                    <dd>{{ connection.lastUsedAt ?? t('ai-connector.page.never') }}</dd>
                </dl>

                <template #footer>
                    <div class="app-cluster">
                        <AppButton variant="danger" size="s" data-action="revoke" @click="pending = { action: 'revoke', connection }">
                            {{ t('ai-connector.page.revoke') }}
                        </AppButton>
                        <template v-if="isAdmin">
                            <AppButton
                                variant="danger"
                                size="s"
                                data-action="revoke-client"
                                @click="pending = { action: 'revokeClient', connection }"
                            >
                                {{ t('ai-connector.page.revoke_client') }}
                            </AppButton>
                            <AppButton variant="secondary" size="s" data-action="block" @click="toggleBlock(connection.userId, connection.blocked)">
                                {{ t(connection.blocked ? 'ai-connector.page.unblock_user' : 'ai-connector.page.block_user') }}
                            </AppButton>
                        </template>
                    </div>
                </template>
            </AppCard>
        </ul>

        <AppCard v-if="isAdmin && blockableUsers.length > 0" data-testid="block-user">
            <template #heading>
                <h2>{{ t('ai-connector.page.block_a_user') }}</h2>
            </template>
            <div class="app-cluster">
                <label for="user-to-block">{{ t('ai-connector.page.user') }}</label>
                <select id="user-to-block" v-model="userToBlock">
                    <option value="">{{ t('ai-connector.page.choose_user') }}</option>
                    <option v-for="candidate in blockableUsers" :key="candidate.id" :value="String(candidate.id)">{{ candidate.name }}</option>
                </select>
                <AppButton variant="secondary" size="s" :disabled="userToBlock === ''" data-action="block-chosen" @click="blockChosen">
                    {{ t('ai-connector.page.block_user') }}
                </AppButton>
            </div>
        </AppCard>

        <AppCard v-if="isAdmin && blockedUsers.length > 0" data-testid="blocked-users">
            <template #heading>
                <h2>{{ t('ai-connector.page.blocked_users') }}</h2>
            </template>
            <ul class="app-stack" data-gap="xs">
                <li v-for="blocked in blockedUsers" :key="blocked.id">
                    <div class="app-cluster" data-justify="between">
                        {{ blocked.name }}
                        <AppButton variant="secondary" size="s" data-action="unblock" @click="toggleBlock(blocked.id, true)">
                            {{ t('ai-connector.page.unblock_user') }}
                        </AppButton>
                    </div>
                </li>
            </ul>
        </AppCard>
    </div>
</template>
