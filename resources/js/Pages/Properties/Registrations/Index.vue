<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import CommandLayout from '@/Layouts/CommandLayout.vue';
import CmdDataTable, { type Column } from '@/Components/Command/DataTable.vue';
import PageTitle from '@/Components/Command/PageTitle.vue';
import { useWorkspace } from '@/composables/useWorkspace';

defineOptions({ layout: CommandLayout });

const { t } = useI18n();
const { workspaceUrl } = useWorkspace();

interface RegistrationRow {
    id: number;
    status: string;
    proposed_name: string | null;
    owner: { id: number; name: string | null };
    island: { id: number; name: string };
    property_type: { id: number; name: string };
    branch: { id: number; name: string } | null;
    room_count: number;
    furnished_status: string;
    target_monthly_rent: number;
    currency_code: string;
    submitted_at: string | null;
    approved_property: { id: number; property_code: string } | null;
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
    registrations: Paginated<RegistrationRow>;
    can_manage: boolean;
    can_verify: boolean;
    is_owner_view: boolean;
    filters: { status: string | null; q: string | null };
}>();

const STATUSES = ['draft', 'submitted', 'under_review', 'changes_requested', 'approved', 'rejected', 'withdrawn'] as const;

function setStatus(status: string | null) {
    router.get(
        workspaceUrl('/property-registrations'),
        { status: status ?? undefined },
        { preserveState: true, preserveScroll: true, replace: true },
    );
}

const columns: Column<RegistrationRow>[] = [
    { key: 'proposed_name', label: t('properties.registration.proposed_name'), sortable: false, width: 'minmax(160px, 1.4fr)' },
    { key: 'owner', label: t('properties.registration.owner'), sortable: false, width: 'minmax(120px, 1fr)' },
    { key: 'island', label: t('properties.registration.island'), sortable: false, width: 'minmax(90px, 0.8fr)' },
    { key: 'attributes', label: t('properties.registration.attributes'), sortable: false, width: 'minmax(130px, 1fr)' },
    { key: 'rent', label: t('properties.registration.target_rent'), sortable: false, width: '120px' },
    { key: 'status', label: t('properties.registration.status'), sortable: false, width: '150px' },
];

function fmtDate(iso: string | null): string {
    if (!iso) return '—';
    return new Date(iso).toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' });
}

function statusColor(status: string): string {
    if (status === 'approved') return 'var(--accent)';
    if (status === 'rejected' || status === 'withdrawn') return 'var(--danger, #e5484d)';
    if (status === 'draft') return 'var(--fg-mute)';
    return 'var(--warning, #f5a524)';
}
</script>

<template>
    <div>
        <Head :title="t('properties.registrations_title')" />

        <PageTitle :title="t('properties.registrations_title')" :subtitle="t('properties.registrations_subtitle')">
            <template #actions>
                <div :style="{ display: 'flex', gap: '6px', flexWrap: 'wrap' }">
                    <button
                        v-for="status in STATUSES"
                        :key="status"
                        type="button"
                        :style="{
                            border: '1px solid var(--border)',
                            background: props.filters.status === status ? 'var(--panel2)' : 'transparent',
                            color: props.filters.status === status ? 'var(--fg)' : 'var(--fg-mute)',
                            padding: '3px 10px',
                            borderRadius: '999px',
                            fontSize: '11px',
                            cursor: 'pointer',
                            fontFamily: 'inherit',
                        }"
                        @click="setStatus(props.filters.status === status ? null : status)"
                    >
                        {{ t(`properties.status_${status}`) }}
                    </button>
                </div>
            </template>
        </PageTitle>

        <CmdDataTable
            :rows="props.registrations"
            :columns="columns"
            :empty-text="t('properties.registrations_empty')"
            :local-search="false"
        >
            <template #cell:proposed_name="{ row }">
                <Link
                    :href="workspaceUrl(`/property-registrations/${row.id}`)"
                    :style="{ display: 'flex', flexDirection: 'column', gap: '2px', textDecoration: 'none' }"
                >
                    <span :style="{ color: 'var(--fg)', fontSize: '13px' }">{{ row.proposed_name || t('properties.registration.untitled') }}</span>
                    <span :style="{ color: 'var(--fg-mute)', fontSize: '10.5px' }">
                        {{ row.property_type.name }}
                        <template v-if="row.approved_property"> · {{ row.approved_property.property_code }}</template>
                    </span>
                </Link>
            </template>

            <template #cell:owner="{ row }">
                <span :style="{ color: 'var(--fg-dim)', fontSize: '12.5px' }">{{ row.owner.name || '—' }}</span>
            </template>

            <template #cell:island="{ row }">
                <span :style="{ color: 'var(--fg-dim)', fontSize: '12.5px' }">{{ row.island.name }}</span>
                <span v-if="row.branch" :style="{ display: 'block', color: 'var(--fg-mute)', fontSize: '10.5px' }">{{ row.branch.name }}</span>
            </template>

            <template #cell:attributes="{ row }">
                <span :style="{ color: 'var(--fg-dim)', fontSize: '12.5px' }">
                    {{ t('properties.registration.rooms', row.room_count) }} · {{ t(`properties.furnished_${row.furnished_status}`) }}
                </span>
            </template>

            <template #cell:rent="{ row }">
                <span class="cmd-mono" :style="{ color: 'var(--fg-dim)', fontSize: '12px' }">
                    {{ new Intl.NumberFormat(undefined, { maximumFractionDigits: 0 }).format(row.target_monthly_rent) }}
                    {{ row.currency_code }}
                </span>
                <span :style="{ display: 'block', color: 'var(--fg-mute)', fontSize: '10.5px' }">{{ fmtDate(row.submitted_at) }}</span>
            </template>

            <template #cell:status="{ row }">
                <span :style="{ display: 'inline-flex', alignItems: 'center', gap: '5px', fontSize: '11.5px', color: statusColor(row.status) }">
                    <span :style="{ width: '6px', height: '6px', borderRadius: '50%', background: statusColor(row.status) }" />
                    {{ t(`properties.status_${row.status}`) }}
                </span>
            </template>
        </CmdDataTable>
    </div>
</template>
