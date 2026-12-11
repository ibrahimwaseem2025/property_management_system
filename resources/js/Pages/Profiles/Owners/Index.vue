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

interface OwnerRow {
    // DataTable rows key on this id (profile id, or a user-derived key
    // for owner/client members without a profile yet).
    id: number | string;
    user: { id: number; name: string; email: string };
    profile_id: number | null;
    status: string | null;
    verified_at: string | null;
    phone: string | null;
    island: string | null;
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
    owners: Paginated<OwnerRow>;
    can_manage: boolean;
    search: string | null;
}>();

// Members holding the Owner role but without a profile row — the create
// dialog's options.
const candidates = (): OwnerRow[] => props.owners.data.filter((row) => row.profile_id === null);

const search = ref(props.search ?? '');

function reload() {
    router.get(workspaceUrl('/owners'), { q: search.value || undefined }, { preserveState: true, preserveScroll: true, replace: true });
}
function onSearch(value: string) {
    search.value = value;
    reload();
}

// ── Create profile for an Owner-role member without one yet.
const createOpen = ref(false);
const form = useForm<{ user_id: string; phone: string; island: string }>({
    user_id: '',
    phone: '',
    island: '',
});

function openCreate() {
    const first = candidates()[0];
    form.user_id = first ? String(first.user.id) : '';
    form.phone = '';
    form.island = '';
    form.clearErrors();
    createOpen.value = true;
}
function submitCreate() {
    form.post(workspaceUrl('/owners'), {
        onSuccess: () => { createOpen.value = false; },
    });
}

const columns: Column<OwnerRow>[] = [
    { key: 'name', label: t('profiles.name'), sortable: false, width: 'minmax(160px, 1.4fr)' },
    { key: 'phone', label: t('profiles.phone'), sortable: false, width: 'minmax(110px, 1fr)' },
    { key: 'island', label: t('profiles.island'), sortable: false, width: 'minmax(90px, 1fr)' },
    { key: 'status', label: t('profiles.profile_status'), sortable: false, width: '130px' },
    { key: 'created_at', label: t('profiles.created_at'), sortable: false, width: '120px' },
];

function fmtDate(iso: string | null): string {
    if (!iso) return '—';
    return new Date(iso).toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' });
}

// Lifecycle chip colours (Command tokens only): pending = warning amber,
// active = accent, suspended = danger. No profile = muted.
function statusColor(status: string | null): string {
    if (!status) return 'var(--fg-mute)';
    if (status === 'active') return 'var(--accent)';
    if (status === 'suspended') return 'var(--danger, #e5484d)';
    return 'var(--warning, #f5a524)';
}

function statusLabel(status: string | null): string {
    if (!status) return t('profiles.no_profile_yet');
    return t(`profiles.status_${status}`);
}
</script>

<template>
    <div>
        <Head :title="t('profiles.owners_title')" />
        <CommandDialog v-model:visible="createOpen" :title="t('profiles.create_title')" width="440px">
            <form :style="{ display: 'flex', flexDirection: 'column', gap: '12px' }" @submit.prevent="submitCreate">
                <div v-if="candidates().length === 0" :style="{ fontSize: '12.5px', color: 'var(--fg-mute)' }">
                    {{ t('profiles.no_candidates') }}
                </div>
                <template v-else>
                    <div>
                        <label :style="{ display: 'block', fontSize: '10px', color: 'var(--fg-mute)', marginBottom: '6px' }">
                            {{ t('profiles.owner_person') }}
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
                    <Field v-model="form.island" :label="t('profiles.island')" :error="form.errors.island" />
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

        <PageTitle :title="t('profiles.owners_title')" :subtitle="t('profiles.owners_count', props.owners.total)">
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
            :rows="props.owners"
            :columns="columns"
            v-model:search="search"
            :local-search="false"
            :search-placeholder="t('profiles.search_placeholder')"
            :empty-text="t('profiles.owners_empty')"
            @update:search="onSearch"
        >
            <template #cell:name="{ row }">
                <Link
                    v-if="row.profile_id"
                    :href="workspaceUrl(`/owners/${row.profile_id}`)"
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

            <template #cell:island="{ row }">
                <span :style="{ color: row.island ? 'var(--fg-dim)' : 'var(--fg-mute)', fontSize: '12.5px' }">
                    {{ row.island || '—' }}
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

            <template #cell:created_at="{ row }">
                <span :style="{ color: 'var(--fg-mute)', fontSize: '12px' }">{{ fmtDate(row.created_at) }}</span>
            </template>
        </CmdDataTable>
    </div>
</template>
