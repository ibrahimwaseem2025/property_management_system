<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import CommandLayout from '@/Layouts/CommandLayout.vue';
import CmdDataTable, { type Column } from '@/Components/Command/DataTable.vue';
import CommandDialog from '@/Components/Command/Dialog.vue';
import Field from '@/Components/Command/Field.vue';
import Icon from '@/Components/Command/Icon.vue';
import PageTitle from '@/Components/Command/PageTitle.vue';
import { useWorkspace } from '@/composables/useWorkspace';

defineOptions({ layout: CommandLayout });

const { t } = useI18n();
const { workspaceUrl } = useWorkspace();

interface ClientRow {
    // DataTable rows key on this id (profile id, or a user-derived key
    // for owner/client members without a profile yet).
    id: number | string;
    user: { id: number; name: string; email: string };
    profile_id: number | null;
    status: string | null;
    verified_at: string | null;
    phone: string | null;
    nationality: string | null;
    budget: { max_rent_budget: string | null; currency: string } | null;
    created_at: string | null;
}

interface Paginated<T> {
    data: T[];
    current_page: number;
    last_page: number;
    total: number;
    links: Array<{ url: string | null; label: string; active: boolean }>;
}

const props = defineProps<{
    clients: Paginated<ClientRow>;
    can_manage: boolean;
    search: string | null;
}>();

const candidates = (): ClientRow[] => props.clients.data.filter((row) => row.profile_id === null);

const search = ref(props.search ?? '');

function reload() {
    router.get(workspaceUrl('/clients'), { q: search.value || undefined }, { preserveState: true, preserveScroll: true, replace: true });
}
function onSearch(value: string) {
    search.value = value;
    reload();
}

const createOpen = ref(false);
const form = useForm<{ user_id: string; phone: string; nationality: string }>({
    user_id: '',
    phone: '',
    nationality: '',
});

function openCreate() {
    const first = candidates()[0];
    form.user_id = first ? String(first.user.id) : '';
    form.phone = '';
    form.nationality = '';
    form.clearErrors();
    createOpen.value = true;
}
function submitCreate() {
    form.post(workspaceUrl('/clients'), {
        onSuccess: () => { createOpen.value = false; },
    });
}

const columns: Column<ClientRow>[] = [
    { key: 'name', label: t('profiles.name'), sortable: false, width: 'minmax(160px, 1.4fr)' },
    { key: 'phone', label: t('profiles.phone'), sortable: false, width: 'minmax(110px, 1fr)' },
    { key: 'nationality', label: t('profiles.nationality'), sortable: false, width: 'minmax(90px, 1fr)' },
    { key: 'budget', label: t('profiles.budget'), sortable: false, width: 'minmax(100px, 1fr)', align: 'right' },
    { key: 'status', label: t('profiles.profile_status'), sortable: false, width: '130px' },
];

function fmtBudget(row: ClientRow): string {
    if (!row.budget?.max_rent_budget) return '—';
    return `${row.budget.max_rent_budget} ${row.budget.currency}`;
}

// Lifecycle chip colours (Command tokens only): pending = warning amber,
// active = accent, blocked = danger, inactive = muted.
function statusColor(status: string | null): string {
    if (!status) return 'var(--fg-mute)';
    if (status === 'active') return 'var(--accent)';
    if (status === 'blocked') return 'var(--danger, #e5484d)';
    if (status === 'inactive') return 'var(--fg-mute)';
    return 'var(--warning, #f5a524)';
}

function statusLabel(status: string | null): string {
    if (!status) return t('profiles.no_profile_yet');
    return t(`profiles.status_${status}`);
}
</script>

<template>
    <div>
        <Head :title="t('profiles.clients_title')" />
        <CommandDialog v-model:visible="createOpen" :title="t('profiles.create_title_client')" width="440px">
            <form :style="{ display: 'flex', flexDirection: 'column', gap: '12px' }" @submit.prevent="submitCreate">
                <div v-if="candidates().length === 0" :style="{ fontSize: '12.5px', color: 'var(--fg-mute)' }">
                    {{ t('profiles.no_candidates_client') }}
                </div>
                <template v-else>
                    <div>
                        <label :style="{ display: 'block', fontSize: '10px', color: 'var(--fg-mute)', marginBottom: '6px' }">
                            {{ t('profiles.client_person') }}
                        </label>
                        <select
                            v-model="form.user_id"
                            :style="{ width: '100%', background: 'var(--panel2)', border: '1px solid var(--border)', borderRadius: '5px', padding: '8px 10px', color: 'var(--fg)', fontSize: '13px' }"
                        >
                            <option v-for="row in candidates()" :key="row.user.id" :value="String(row.user.id)">
                                {{ row.user.name }} — {{ row.user.email }}
                            </option>
                        </select>
                        <div v-if="form.errors.user_id" :style="{ color: 'var(--danger, #e5484d)', fontSize: '11px', marginTop: '4px' }">
                            {{ form.errors.user_id }}
                        </div>
                    </div>
                    <Field v-model="form.phone" :label="t('profiles.phone')" :error="form.errors.phone" />
                    <Field v-model="form.nationality" :label="t('profiles.nationality')" :error="form.errors.nationality" />
                </template>
                <div :style="{ display: 'flex', justifyContent: 'flex-end', gap: '8px' }">
                    <button type="button" class="cmd-btn" @click="createOpen = false">{{ t('profiles.cancel') }}</button>
                    <button
                        v-if="candidates().length > 0"
                        type="submit"
                        :disabled="form.processing"
                        :style="{ background: 'var(--accent)', color: 'var(--accent-fg)', border: 'none', padding: '6px 14px', borderRadius: '5px', fontSize: '12px', fontWeight: 500, cursor: 'pointer', fontFamily: 'inherit', opacity: form.processing ? 0.6 : 1 }"
                    >
                        {{ t('profiles.create') }}
                    </button>
                </div>
            </form>
        </CommandDialog>

        <PageTitle :title="t('profiles.clients_title')" :subtitle="t('profiles.clients_count', props.clients.total)">
            <template #actions>
                <button
                    v-if="can_manage"
                    type="button"
                    :style="{ background: 'var(--accent)', color: 'var(--accent-fg)', border: 'none', padding: '5px 11px', borderRadius: '5px', fontSize: '11.5px', fontWeight: 500, display: 'inline-flex', alignItems: 'center', gap: '5px', cursor: 'pointer', fontFamily: 'inherit' }"
                    @click="openCreate"
                >
                    <Icon name="plus" :size="12" />
                    {{ t('profiles.create') }}
                </button>
            </template>
        </PageTitle>

        <CmdDataTable
            :rows="props.clients"
            :columns="columns"
            v-model:search="search"
            :local-search="false"
            :search-placeholder="t('profiles.search_placeholder')"
            :empty-text="t('profiles.clients_empty')"
            @update:search="onSearch"
        >
            <template #cell:name="{ row }">
                <Link
                    v-if="row.profile_id"
                    :href="workspaceUrl(`/clients/${row.profile_id}`)"
                    :style="{ display: 'flex', flexDirection: 'column', gap: '2px', textDecoration: 'none' }"
                >
                    <span :style="{ color: 'var(--fg)', fontSize: '13px' }">{{ row.user.name }}</span>
                    <span :style="{ color: 'var(--fg-mute)', fontSize: '10.5px' }">{{ row.user.email }}</span>
                </Link>
                <span v-else :style="{ display: 'flex', flexDirection: 'column', gap: '2px' }">
                    <span :style="{ color: 'var(--fg-dim)', fontSize: '13px' }">{{ row.user.name }}</span>
                    <span :style="{ color: 'var(--fg-mute)', fontSize: '10.5px' }">{{ row.user.email }}</span>
                </span>
            </template>

            <template #cell:phone="{ row }">
                <span :style="{ color: row.phone ? 'var(--fg-dim)' : 'var(--fg-mute)', fontSize: '12.5px' }">
                    {{ row.phone || '—' }}
                </span>
            </template>

            <template #cell:nationality="{ row }">
                <span :style="{ color: row.nationality ? 'var(--fg-dim)' : 'var(--fg-mute)', fontSize: '12.5px' }">
                    {{ row.nationality || '—' }}
                </span>
            </template>

            <template #cell:budget="{ row }">
                <span :style="{ color: row.budget?.max_rent_budget ? 'var(--fg-dim)' : 'var(--fg-mute)', fontSize: '12.5px' }" class="cmd-mono">
                    {{ fmtBudget(row) }}
                </span>
            </template>

            <template #cell:status="{ row }">
                <span
                    :style="{ display: 'inline-flex', alignItems: 'center', gap: '5px', fontSize: '11.5px', color: statusColor(row.status) }"
                >
                    <span :style="{ width: '6px', height: '6px', borderRadius: '50%', background: statusColor(row.status) }" />
                    {{ statusLabel(row.status) }}
                </span>
            </template>
        </CmdDataTable>
    </div>
</template>
