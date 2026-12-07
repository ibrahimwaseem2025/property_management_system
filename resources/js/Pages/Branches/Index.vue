<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import ConfirmDialog from 'primevue/confirmdialog';
import { useConfirm } from 'primevue/useconfirm';
import CommandLayout from '@/Layouts/CommandLayout.vue';
import CmdDataTable, { type Column } from '@/Components/Command/DataTable.vue';
import CommandDialog from '@/Components/Command/Dialog.vue';
import CmdButton from '@/Components/Command/Button.vue';
import Field from '@/Components/Command/Field.vue';
import Icon from '@/Components/Command/Icon.vue';
import PageTitle from '@/Components/Command/PageTitle.vue';
import { useWorkspace } from '@/composables/useWorkspace';
import { useLiveList } from '@/composables/useLiveList';
import { fetchJson } from '@/utils/fetchJson';

defineOptions({ layout: CommandLayout });

const { t } = useI18n();
const { workspace, workspaceUrl } = useWorkspace();
const confirm = useConfirm();

interface BranchRow {
    id: number;
    name: string;
    slug: string;
    address: string | null;
    is_active: boolean;
    manager: { id: number; name: string } | null;
    staff_count: number;
    created_at: string | null;
}

interface Paginated<T> {
    data: T[];
    current_page: number;
    last_page: number;
    total: number;
    per_page?: number;
    links: Array<{ url: string | null; label: string; active: boolean }>;
}

const props = defineProps<{
    branches: Paginated<BranchRow>;
    can_manage: boolean;
    search: string | null;
    status: 'active' | 'archived' | null;
    stats: { total: number; active: number; archived: number; staff_assigned: number };
}>();

// Live, surgical: a single changed branch fetches only its own row; stats
// refresh cheaply; bulk reloads the slice. No-op when Echo is unavailable.
const liveRows = useLiveList<BranchRow>({
    channel: () => (workspace.value ? `workspace.${workspace.value.id}.resources` : null),
    resource: 'branches',
    source: () => props.branches.data,
    fetchOne: (id) => fetchJson<BranchRow>(workspaceUrl(`/branches/${id}/live-row`)),
    refreshOnly: ['stats'],
    bulkReload: ['branches', 'stats'],
});
const liveBranches = computed(() => ({ ...props.branches, data: liveRows.value }));

const menuItemStyle = { display: 'block', width: '100%', textAlign: 'left' as const, background: 'transparent', border: 'none', padding: '8px 12px', fontSize: '12px', color: 'var(--fg)', cursor: 'pointer', fontFamily: 'inherit' };
const fieldLabelStyle = { display: 'block', fontSize: '10px', color: 'var(--fg-mute)', marginBottom: '6px', letterSpacing: '0.06em', fontWeight: 500 as const };
const statCardStyle = { padding: '10px 16px', minWidth: '96px' };
const statValueStyle = { fontSize: '20px', fontWeight: 600, color: 'var(--fg)', lineHeight: 1.1 };
const statLabelStyle = { fontSize: '10.5px', color: 'var(--fg-mute)', textTransform: 'uppercase' as const, letterSpacing: '0.05em', marginTop: '3px' };

// ── Toolbar state (search / sort / status), round-tripped through the URL.
const urlParams = new URLSearchParams(typeof window !== 'undefined' ? window.location.search : '');
const search = ref(props.search ?? '');
const sortKey = ref<string>(urlParams.get('sort') ?? 'name');
const sortDir = ref<'asc' | 'desc'>((urlParams.get('direction') as 'asc' | 'desc') ?? 'asc');
const status = ref<'active' | 'archived' | null>(props.status);

function reload(overrides: Record<string, string | undefined> = {}) {
    const sorted = sortKey.value !== 'name' || sortDir.value !== 'asc';
    const query: Record<string, string | undefined> = {
        q: search.value || undefined,
        sort: sorted ? sortKey.value : undefined,
        direction: sorted ? sortDir.value : undefined,
        status: status.value ?? undefined,
        ...overrides,
    };
    router.get(workspaceUrl('/branches'), query, { preserveState: true, preserveScroll: true, replace: true });
}

function onSearch(value: string) {
    search.value = value;
    reload();
}
function onSort(payload: { key: string; dir: 'asc' | 'desc' }) {
    sortKey.value = payload.key;
    sortDir.value = payload.dir;
    reload();
}
function onStatus(next: 'active' | 'archived' | null) {
    status.value = next;
    reload();
}

// ── Column visibility (persisted). `name` is always shown.
const TOGGLEABLE = ['manager', 'address', 'created_at'];
const STORAGE_KEY = 'branches.columns';
function readHiddenColumns(): string[] {
    if (typeof window === 'undefined') return [];
    try {
        const stored = window.localStorage.getItem(STORAGE_KEY);
        const parsed = stored ? JSON.parse(stored) : [];
        return Array.isArray(parsed) ? parsed.filter((k): k is string => typeof k === 'string') : [];
    } catch {
        return [];
    }
}
const hidden = ref<Set<string>>(new Set(readHiddenColumns()));
const columnsOpen = ref(false);

const allColumns: Column<BranchRow>[] = [
    { key: 'name', label: t('branch.name'), sortable: true, width: 'minmax(150px, 1.6fr)' },
    { key: 'manager', label: t('branch.manager'), sortable: false, width: 'minmax(120px, 1fr)' },
    { key: 'address', label: t('branch.address'), sortable: false, width: 'minmax(0, 1.6fr)' },
    { key: 'status', label: t('branch.status'), sortable: false, width: '110px' },
    { key: 'staff_count', label: t('branch.staff_count'), sortable: true, width: '90px', align: 'right', mono: true },
    { key: 'created_at', label: t('branch.created_at'), sortable: true, width: '130px' },
];
const columns = computed<Column<BranchRow>[]>(() => allColumns.filter((c) => c.key === 'name' || !hidden.value.has(c.key)));

function toggleColumn(key: string) {
    const next = new Set(hidden.value);
    next.has(key) ? next.delete(key) : next.add(key);
    hidden.value = next;
    localStorage.setItem(STORAGE_KEY, JSON.stringify([...next]));
}

// ── Create.
const createOpen = ref(false);
const form = useForm<{ name: string; address: string; is_active: boolean }>({ name: '', address: '', is_active: true });

function openCreate() {
    form.reset();
    form.clearErrors();
    createOpen.value = true;
}
function submitCreate() {
    form.post(workspaceUrl('/branches'), {
        onSuccess: () => { createOpen.value = false; },
    });
}

const columnsWrap = ref<HTMLElement | null>(null);
function onDocPointerDown(e: PointerEvent) {
    const target = e.target as Node;
    if (columnsOpen.value && columnsWrap.value && !columnsWrap.value.contains(target)) columnsOpen.value = false;
}
function onEscape(e: KeyboardEvent) {
    if (e.key === 'Escape') { columnsOpen.value = false; }
}
onMounted(() => {
    document.addEventListener('pointerdown', onDocPointerDown);
    document.addEventListener('keydown', onEscape);
});
onBeforeUnmount(() => {
    document.removeEventListener('pointerdown', onDocPointerDown);
    document.removeEventListener('keydown', onEscape);
});
</script>

<template>
    <div>
        <Head :title="t('branch.head_title')" />
        <ConfirmDialog group="branches-index" />

        <PageTitle :title="t('branch.title')" :subtitle="t('branch.count', props.branches.total)">
            <template #actions>
                <button
                    v-if="can_manage"
                    type="button"
                    :style="{ background: 'var(--accent)', color: 'var(--accent-fg)', border: 'none', padding: '5px 11px', borderRadius: '5px', fontSize: '11.5px', fontWeight: 500, display: 'inline-flex', alignItems: 'center', gap: '5px', cursor: 'pointer', fontFamily: 'inherit' }"
                    @click="openCreate"
                >
                    <Icon name="plus" :size="12" />
                    {{ t('branch.new') }}
                </button>
            </template>
        </PageTitle>

        <!-- Stats strip -->
        <div :style="{ display: 'flex', flexWrap: 'wrap', gap: '10px', marginBottom: '14px' }">
            <div class="cmd-card" :style="statCardStyle">
                <div :style="statValueStyle">{{ props.stats.total }}</div>
                <div :style="statLabelStyle">{{ t('branch.stat_total') }}</div>
            </div>
            <div class="cmd-card" :style="statCardStyle">
                <div :style="statValueStyle">{{ props.stats.active }}</div>
                <div :style="statLabelStyle">{{ t('branch.stat_active') }}</div>
            </div>
            <div class="cmd-card" :style="statCardStyle">
                <div :style="statValueStyle">{{ props.stats.archived }}</div>
                <div :style="statLabelStyle">{{ t('branch.stat_archived') }}</div>
            </div>
            <div class="cmd-card" :style="statCardStyle">
                <div :style="statValueStyle">{{ props.stats.staff_assigned }}</div>
                <div :style="statLabelStyle">{{ t('branch.stat_staff') }}</div>
            </div>
        </div>

        <!-- Toolbar: status filter + column toggle -->
        <div :style="{ display: 'flex', alignItems: 'center', gap: '8px', marginBottom: '10px', flexWrap: 'wrap' }">
            <div :style="{ display: 'flex', gap: '4px' }">
                <button
                    v-for="option in [
                        { key: null, label: t('branch.filter_all') },
                        { key: 'active', label: t('branch.active') },
                        { key: 'archived', label: t('branch.archived') },
                    ]"
                    :key="String(option.key)"
                    type="button"
                    :style="{ background: status === option.key ? 'var(--panel2)' : 'transparent', color: status === option.key ? 'var(--fg)' : 'var(--fg-dim)', border: '1px solid ' + (status === option.key ? 'var(--border)' : 'transparent'), padding: '4px 10px', borderRadius: '5px', fontSize: '11.5px', cursor: 'pointer', fontFamily: 'inherit' }"
                    @click="onStatus(option.key)"
                >{{ option.label }}</button>
            </div>
            <div :style="{ flex: 1 }" />
            <div ref="columnsWrap" :style="{ position: 'relative' }">
                <button
                    type="button"
                    aria-haspopup="menu"
                    :aria-expanded="columnsOpen"
                    :style="{ background: 'var(--panel2)', color: 'var(--fg)', border: '1px solid var(--border)', padding: '5px 11px', borderRadius: '5px', fontSize: '11.5px', display: 'inline-flex', alignItems: 'center', gap: '5px', cursor: 'pointer', fontFamily: 'inherit' }"
                    @click="columnsOpen = !columnsOpen"
                >
                    <Icon name="cog" :size="12" />
                    {{ t('branch.columns') }}
                </button>
                <div
                    v-if="columnsOpen"
                    role="menu"
                    :style="{ position: 'absolute', left: 0, top: 'calc(100% + 4px)', background: 'var(--panel)', border: '1px solid var(--border)', borderRadius: '6px', boxShadow: 'var(--shadow-palette, 0 10px 30px rgba(0,0,0,0.3))', zIndex: 30, padding: '6px', minWidth: '160px' }"
                >
                    <label
                        v-for="col in allColumns.filter((c) => TOGGLEABLE.includes(c.key))"
                        :key="col.key"
                        :style="{ display: 'flex', alignItems: 'center', gap: '8px', padding: '5px 7px', fontSize: '12px', color: 'var(--fg)', cursor: 'pointer', borderRadius: '4px' }"
                    >
                        <input type="checkbox" :checked="!hidden.has(col.key)" :style="{ accentColor: 'var(--accent)' }" @change="toggleColumn(col.key)" />
                        {{ col.label }}
                    </label>
                </div>
            </div>
        </div>

        <CmdDataTable
            :rows="liveBranches"
            :columns="columns"
            v-model:search="search"
            v-model:sort-key="sortKey"
            v-model:sort-dir="sortDir"
            :local-search="false"
            :local-sort="false"
            :search-placeholder="t('branch.search_placeholder')"
            :empty-text="t('branch.empty')"
            @update:search="onSearch"
            @sort="onSort"
        >
            <template #cell:name="{ row }">
                <Link
                    :href="workspaceUrl(`/branches/${row.id}`)"
                    :style="{ display: 'flex', flexDirection: 'column', gap: '2px', textDecoration: 'none' }"
                >
                    <span :style="{ color: 'var(--fg)', fontSize: '13px' }">{{ row.name }}</span>
                    <span class="cmd-mono" :style="{ color: 'var(--fg-mute)', fontSize: '10.5px' }">{{ row.slug }}</span>
                </Link>
            </template>

            <template #cell:manager="{ row }">
                <span :style="{ color: row.manager ? 'var(--fg-dim)' : 'var(--fg-mute)', fontSize: '12.5px' }">
                    {{ row.manager?.name || '—' }}
                </span>
            </template>

            <template #cell:address="{ row }">
                <span :style="{ color: row.address ? 'var(--fg-dim)' : 'var(--fg-mute)', overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap', display: 'block', fontSize: '12.5px' }">
                    {{ row.address || '—' }}
                </span>
            </template>

            <template #cell:status="{ row }">
                <span
                    :style="{ display: 'inline-flex', alignItems: 'center', gap: '5px', fontSize: '11.5px', color: row.is_active ? 'var(--accent)' : 'var(--fg-mute)' }"
                >
                    <span :style="{ width: '6px', height: '6px', borderRadius: '50%', background: row.is_active ? 'var(--accent)' : 'var(--fg-mute)' }" />
                    {{ row.is_active ? t('branch.active') : t('branch.archived') }}
                </span>
            </template>

            <template #cell:staff_count="{ row }">
                <span :style="{ color: row.staff_count ? 'var(--fg)' : 'var(--fg-mute)' }">{{ row.staff_count }}</span>
            </template>

            <template #cell:created_at="{ row }">
                <span :style="{ color: 'var(--fg-mute)', fontSize: '12px' }">{{ row.created_at?.slice(0, 10) || '—' }}</span>
            </template>
        </CmdDataTable>

        <!-- Create dialog -->
        <CommandDialog v-model:visible="createOpen" :title="t('branch.new')" width="480px">
            <form @submit.prevent="submitCreate" :style="{ display: 'flex', flexDirection: 'column', gap: '12px' }">
                <Field v-model="form.name" :label="t('branch.name')" :error="form.errors.name" required autofocus :placeholder="t('branch.name_placeholder')" />
                <div>
                    <label class="cmd-mono cmd-uc" :style="fieldLabelStyle">{{ t('branch.address') }}</label>
                    <input
                        v-model="form.address"
                        type="text"
                        :placeholder="t('branch.address_placeholder')"
                        :style="{ width: '100%', background: 'var(--panel2)', border: `1px solid ${form.errors.address ? 'var(--danger)' : 'var(--border)'}`, borderRadius: '5px', padding: '8px 10px', color: 'var(--fg)', fontSize: '13px', outline: 'none', fontFamily: 'inherit' }"
                    />
                    <div v-if="form.errors.address" :style="{ color: 'var(--danger)', fontSize: '11px', marginTop: '4px' }">{{ form.errors.address }}</div>
                </div>
                <label :style="{ display: 'flex', alignItems: 'center', gap: '8px', fontSize: '12.5px', color: 'var(--fg)', cursor: 'pointer' }">
                    <input v-model="form.is_active" type="checkbox" :style="{ accentColor: 'var(--accent)' }" />
                    {{ t('branch.active_hint') }}
                </label>
                <button type="submit" :style="{ display: 'none' }" aria-hidden="true" />
            </form>
            <template #footer>
                <CmdButton variant="ghost" size="sm" @click="createOpen = false">{{ t('common.cancel') }}</CmdButton>
                <CmdButton variant="primary" size="sm" :loading="form.processing" @click="submitCreate">
                    <template #icon><Icon name="plus" :size="12" /></template>
                    {{ t('branch.create') }}
                </CmdButton>
            </template>
        </CommandDialog>
    </div>
</template>

<style scoped>
.cmd-menu-item:hover {
    background: var(--row-hover);
}
</style>
