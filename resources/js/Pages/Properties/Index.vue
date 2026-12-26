<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import CommandLayout from '@/Layouts/CommandLayout.vue';
import CmdDataTable, { type Column } from '@/Components/Command/DataTable.vue';
import PageTitle from '@/Components/Command/PageTitle.vue';
import { useWorkspace } from '@/composables/useWorkspace';

defineOptions({ layout: CommandLayout });

const { t } = useI18n();
const { workspaceUrl } = useWorkspace();

interface PropertyRow {
    id: number;
    property_code: string;
    name: string;
    property_type: { id: number; name: string };
    island: { id: number; name: string };
    branch: { id: number; name: string };
    operational_status: string;
    unit_count: number;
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
    properties: Paginated<PropertyRow>;
    can_manage: boolean;
    is_owner_view: boolean;
    visible_branches: { id: number; name: string }[];
    filters: { q: string | null; operational_status: string | null; branch_id: number | null };
}>();

const STATUSES = ['active', 'inactive', 'under_maintenance', 'retired'] as const;
const search = ref(props.filters.q ?? '');

function reload() {
    router.get(
        workspaceUrl('/properties'),
        {
            q: search.value || undefined,
            operational_status: props.filters.operational_status ?? undefined,
            branch_id: props.filters.branch_id ?? undefined,
        },
        { preserveState: true, preserveScroll: true, replace: true },
    );
}

function setBranch(branchId: number | null) {
    router.get(
        workspaceUrl('/properties'),
        {
            q: search.value || undefined,
            operational_status: props.filters.operational_status ?? undefined,
            branch_id: branchId ?? undefined,
        },
        { preserveState: true, preserveScroll: true, replace: true },
    );
}

function onBranchChange(event: Event) {
    const target = event.target;
    if (!(target instanceof HTMLSelectElement)) return;
    setBranch(target.value === '' ? null : Number(target.value));
}

function onSearch(value: string) {
    search.value = value;
    reload();
}

function setStatus(status: string | null) {
    router.get(
        workspaceUrl('/properties'),
        {
            q: search.value || undefined,
            operational_status: status ?? undefined,
            branch_id: props.filters.branch_id ?? undefined,
        },
        { preserveState: true, preserveScroll: true, replace: true },
    );
}

const columns: Column<PropertyRow>[] = [
    { key: 'property_code', label: t('properties.property.code'), sortable: false, width: '140px' },
    { key: 'name', label: t('properties.property.name'), sortable: false, width: 'minmax(170px, 1.4fr)' },
    { key: 'type_island', label: t('properties.property.type_island'), sortable: false, width: 'minmax(140px, 1fr)' },
    { key: 'branch', label: t('properties.property.branch'), sortable: false, width: 'minmax(110px, 0.8fr)' },
    { key: 'unit_count', label: t('properties.property.units'), sortable: false, width: '80px' },
    { key: 'operational_status', label: t('properties.property.status'), sortable: false, width: '160px' },
];

function statusColor(status: string): string {
    if (status === 'active') return 'var(--accent)';
    if (status === 'retired' || status === 'inactive') return 'var(--fg-mute)';
    return 'var(--warning, #f5a524)';
}
</script>

<template>
    <div>
        <Head :title="t('properties.title')" />

        <PageTitle :title="t('properties.title')" :subtitle="t('properties.subtitle')">
            <template #actions>
                <div :style="{ display: 'flex', gap: '6px', flexWrap: 'wrap', alignItems: 'center' }">
                    <!-- H2.2: the branch picker lists ONLY the server-side
                         visible branches; a stale or foreign selection is
                         resolved to an empty (never leaking) result. -->
                    <select
                        v-if="!props.is_owner_view && props.visible_branches.length > 0"
                        :value="props.filters.branch_id ?? ''"
                        :aria-label="t('properties.branch_filter')"
                        :style="{
                            border: '1px solid var(--border)',
                            background: 'transparent',
                            color: 'var(--fg)',
                            padding: '3px 10px',
                            borderRadius: '999px',
                            fontSize: '11px',
                            fontFamily: 'inherit',
                            cursor: 'pointer',
                        }"
                        @change="onBranchChange"
                    >
                        <option value="">{{ t('properties.branch_all') }}</option>
                        <option v-for="branch in props.visible_branches" :key="branch.id" :value="branch.id">
                            {{ branch.name }}
                        </option>
                    </select>
                    <button
                        v-for="status in STATUSES"
                        :key="status"
                        type="button"
                        :style="{
                            border: '1px solid var(--border)',
                            background: props.filters.operational_status === status ? 'var(--panel2)' : 'transparent',
                            color: props.filters.operational_status === status ? 'var(--fg)' : 'var(--fg-mute)',
                            padding: '3px 10px',
                            borderRadius: '999px',
                            fontSize: '11px',
                            cursor: 'pointer',
                            fontFamily: 'inherit',
                        }"
                        @click="setStatus(props.filters.operational_status === status ? null : status)"
                    >
                        {{ t(`properties.op_status_${status}`) }}
                    </button>
                </div>
            </template>
        </PageTitle>

        <CmdDataTable
            :rows="props.properties"
            :columns="columns"
            v-model:search="search"
            :local-search="false"
            :search-placeholder="t('properties.property.search_placeholder')"
            :empty-text="t('properties.empty')"
            @update:search="onSearch"
        >
            <template #cell:property_code="{ row }">
                <Link
                    :href="workspaceUrl(`/properties/${row.id}`)"
                    class="cmd-mono"
                    :style="{ color: 'var(--accent)', textDecoration: 'none', fontSize: '12px' }"
                >
                    {{ row.property_code }}
                </Link>
            </template>

            <template #cell:name="{ row }">
                <span :style="{ color: 'var(--fg)', fontSize: '13px' }">{{ row.name }}</span>
            </template>

            <template #cell:type_island="{ row }">
                <span :style="{ color: 'var(--fg-dim)', fontSize: '12.5px' }">{{ row.property_type.name }}</span>
                <span :style="{ display: 'block', color: 'var(--fg-mute)', fontSize: '10.5px' }">{{ row.island.name }}</span>
            </template>

            <template #cell:branch="{ row }">
                <span :style="{ color: 'var(--fg-dim)', fontSize: '12.5px' }">{{ row.branch.name }}</span>
            </template>

            <template #cell:unit_count="{ row }">
                <span class="cmd-mono" :style="{ color: 'var(--fg-dim)', fontSize: '12px' }">{{ row.unit_count }}</span>
            </template>

            <template #cell:operational_status="{ row }">
                <span :style="{ display: 'inline-flex', alignItems: 'center', gap: '5px', fontSize: '11.5px', color: statusColor(row.operational_status) }">
                    <span :style="{ width: '6px', height: '6px', borderRadius: '50%', background: statusColor(row.operational_status) }" />
                    {{ t(`properties.op_status_${row.operational_status}`) }}
                </span>
            </template>
        </CmdDataTable>
    </div>
</template>
