<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import CommandLayout from '@/Layouts/CommandLayout.vue';
import CommandDialog from '@/Components/Command/Dialog.vue';
import Field from '@/Components/Command/Field.vue';
import PageTitle from '@/Components/Command/PageTitle.vue';
import { useWorkspace } from '@/composables/useWorkspace';

defineOptions({ layout: CommandLayout });

const { t } = useI18n();
const { workspaceUrl } = useWorkspace();

interface PropertyDetail {
    id: number;
    property_code: string;
    name: string;
    description: string | null;
    property_type: { id: number; name: string };
    island: { id: number; name: string };
    local_area: { id: number; name: string } | null;
    branch: { id: number; name: string };
    address: { house_name: string | null; plot_name: string | null; goalhi: string | null; address_line: string | null };
    operational_status: string;
    year_built: number | null;
    total_floors: number | null;
    created_by: string | null;
    created_at: string | null;
}

interface UnitRow {
    id: number;
    unit_code: string;
    floor_number: number | null;
    bedrooms: number;
    bathrooms: number | null;
    area_sqm: number | null;
    furnished_status: string;
    operational_status: string;
}

interface OwnershipRow {
    id: number;
    owner: { id: number; name: string | null };
    ownership_percentage: number | null;
    valid_from: string;
    valid_until: string | null;
    verification_status: string;
    is_current: boolean;
}

interface AgreementRow {
    id: number;
    agreement_reference: string;
    status: string;
    owner: { id: number; name: string | null };
    effective_from: string;
    effective_until: string | null;
    fee_type: string | null;
    fee_value: number | null;
}

interface MediaRow {
    id: number;
    file_item_id: number | null;
    caption: string | null;
    display_order: number;
    is_primary: boolean;
}

const props = defineProps<{
    property: PropertyDetail;
    units: UnitRow[];
    ownerships: OwnershipRow[];
    current_ownership_sum: string;
    agreements: AgreementRow[];
    media: MediaRow[];
    can: { manage: boolean; verify: boolean };
}>();

const base = workspaceUrl(`/properties/${props.property.id}`);

// ── Operational status (property lifecycle) ────────────────────────────────
const statusForm = useForm<{ operational_status: string }>({ operational_status: props.property.operational_status });
function setStatus(status: string) {
    statusForm.operational_status = status;
    statusForm.patch(`${base}/operational-status`, { preserveScroll: true });
}

// ── Add unit ───────────────────────────────────────────────────────────────
const unitOpen = ref(false);
const unitForm = useForm({
    unit_code: '',
    floor_number: '',
    bedrooms: '1',
    bathrooms: '',
    area_sqm: '',
    furnished_status: 'unfurnished',
});
function openUnit() {
    unitForm.reset();
    unitOpen.value = true;
}
function submitUnit() {
    unitForm.post(`${base}/units`, {
        preserveScroll: true,
        onSuccess: () => { unitOpen.value = false; },
    });
}

// ── Attach gallery media ───────────────────────────────────────────────────
const mediaOpen = ref(false);
const mediaForm = useForm<{ file_item_id: string; caption: string; display_order: string; is_primary: boolean }>({
    file_item_id: '',
    caption: '',
    display_order: '0',
    is_primary: false,
});
function openMedia() {
    mediaForm.reset();
    mediaOpen.value = true;
}
function submitMedia() {
    mediaForm.post(`${base}/media`, {
        preserveScroll: true,
        onSuccess: () => { mediaOpen.value = false; },
    });
}
function setPrimary(media: MediaRow) {
    useForm({}).patch(`${base}/media/${media.id}/primary`, { preserveScroll: true });
}
function removeMedia(media: MediaRow) {
    useForm({}).delete(`${base}/media/${media.id}`, { preserveScroll: true });
}

function fmtDate(value: string | null): string {
    if (!value) return '—';
    return new Date(value).toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' });
}

function statusColor(status: string): string {
    if (status === 'active') return 'var(--accent)';
    if (status === 'retired' || status === 'inactive' || status === 'unavailable') return 'var(--fg-mute)';
    return 'var(--warning, #f5a524)';
}

const actionStyle = {
    border: '1px solid var(--border)',
    background: 'transparent',
    color: 'var(--fg)',
    padding: '5px 11px',
    borderRadius: '5px',
    fontSize: '11.5px',
    cursor: 'pointer',
    fontFamily: 'inherit',
} as const;

const primaryStyle = { ...actionStyle, border: 'none', background: 'var(--accent)', color: 'var(--accent-fg)' } as const;

const opStatuses = ['active', 'inactive', 'under_maintenance', 'retired'] as const;
const furnishedStatuses = ['unfurnished', 'semi_furnished', 'furnished'] as const;

const selectStyle = {
    width: '100%',
    background: 'var(--panel2)',
    border: '1px solid var(--border)',
    borderRadius: '5px',
    padding: '8px 10px',
    color: 'var(--fg)',
    fontSize: '13px',
} as const;

const thStyle = { textAlign: 'left', fontSize: '10.5px', color: 'var(--fg-mute)', fontWeight: 500, padding: '6px 8px' } as const;
const tdStyle = { fontSize: '12.5px', color: 'var(--fg-dim)', padding: '6px 8px', borderTop: '1px solid var(--border)' } as const;
</script>

<template>
    <div>
        <Head :title="`${props.property.property_code} — ${props.property.name}`" />

        <CommandDialog v-model:visible="unitOpen" :title="t('properties.unit.create_title')" width="440px">
            <form :style="{ display: 'flex', flexDirection: 'column', gap: '12px' }" @submit.prevent="submitUnit">
                <Field v-model="unitForm.unit_code" :label="t('properties.unit.code')" :error="unitForm.errors.unit_code" />
                <div :style="{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: '10px' }">
                    <Field v-model="unitForm.floor_number" :label="t('properties.unit.floor')" :error="unitForm.errors.floor_number" />
                    <Field v-model="unitForm.bedrooms" :label="t('properties.unit.bedrooms')" :error="unitForm.errors.bedrooms" />
                </div>
                <div :style="{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: '10px' }">
                    <Field v-model="unitForm.bathrooms" :label="t('properties.unit.bathrooms')" :error="unitForm.errors.bathrooms" />
                    <Field v-model="unitForm.area_sqm" :label="t('properties.unit.area')" :error="unitForm.errors.area_sqm" />
                </div>
                <div>
                    <label :style="{ display: 'block', fontSize: '10px', color: 'var(--fg-mute)', marginBottom: '6px' }">
                        {{ t('properties.unit.furnishing') }}
                    </label>
                    <select v-model="unitForm.furnished_status" :style="selectStyle">
                        <option v-for="value in furnishedStatuses" :key="value" :value="value">{{ t(`properties.furnished_${value}`) }}</option>
                    </select>
                </div>
                <div :style="{ display: 'flex', justifyContent: 'flex-end', gap: '8px' }">
                    <button type="button" class="cmd-btn" @click="unitOpen = false">{{ t('properties.cancel') }}</button>
                    <button type="submit" :disabled="unitForm.processing" :style="primaryStyle">{{ t('properties.unit.create') }}</button>
                </div>
            </form>
        </CommandDialog>

        <CommandDialog v-model:visible="mediaOpen" :title="t('properties.media.create_title')" width="440px">
            <form :style="{ display: 'flex', flexDirection: 'column', gap: '12px' }" @submit.prevent="submitMedia">
                <Field v-model="mediaForm.file_item_id" :label="t('properties.media.file_id')" :error="mediaForm.errors.file_item_id" />
                <Field v-model="mediaForm.caption" :label="t('properties.media.caption')" :error="mediaForm.errors.caption" />
                <label :style="{ display: 'flex', alignItems: 'center', gap: '8px', fontSize: '12.5px', color: 'var(--fg)' }">
                    <input v-model="mediaForm.is_primary" type="checkbox">
                    {{ t('properties.media.is_primary') }}
                </label>
                <div v-if="mediaForm.errors.is_primary" :style="{ color: 'var(--danger, #e5484d)', fontSize: '11px' }">
                    {{ mediaForm.errors.is_primary }}
                </div>
                <div :style="{ display: 'flex', justifyContent: 'flex-end', gap: '8px' }">
                    <button type="button" class="cmd-btn" @click="mediaOpen = false">{{ t('properties.cancel') }}</button>
                    <button type="submit" :disabled="mediaForm.processing" :style="primaryStyle">{{ t('properties.media.attach') }}</button>
                </div>
            </form>
        </CommandDialog>

        <PageTitle :title="props.property.name" :subtitle="`${props.property.property_code} · ${props.property.property_type.name} · ${props.property.island.name}`">
            <template #actions>
                <div v-if="props.can.manage" :style="{ display: 'flex', gap: '6px', flexWrap: 'wrap' }">
                    <button v-for="status in opStatuses" :key="status" type="button" :style="{
                        ...actionStyle,
                        ...(props.property.operational_status === status
                            ? { background: 'var(--panel2)', color: 'var(--fg)' }
                            : {}),
                    }" @click="setStatus(status)">
                        {{ t(`properties.op_status_${status}`) }}
                    </button>
                </div>
            </template>
        </PageTitle>

        <div :style="{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(280px, 1fr))', gap: '14px' }">
            <!-- Overview card -->
            <div class="cmd-card" :style="{ padding: '14px', display: 'flex', flexDirection: 'column', gap: '10px' }">
                <div :style="{ display: 'flex', alignItems: 'center', gap: '6px' }">
                    <span :style="{ width: '7px', height: '7px', borderRadius: '50%', background: statusColor(props.property.operational_status) }" />
                    <span :style="{ fontSize: '12px', color: statusColor(props.property.operational_status) }">
                        {{ t(`properties.op_status_${props.property.operational_status}`) }}
                    </span>
                </div>
                <dl :style="{ display: 'grid', gridTemplateColumns: 'auto 1fr', gap: '5px 14px', margin: 0, fontSize: '12.5px' }">
                    <dt :style="{ color: 'var(--fg-mute)' }">{{ t('properties.property.branch') }}</dt>
                    <dd :style="{ margin: 0, color: 'var(--fg)' }">{{ props.property.branch.name }}</dd>
                    <dt :style="{ color: 'var(--fg-mute)' }">{{ t('properties.property.location') }}</dt>
                    <dd :style="{ margin: 0, color: 'var(--fg)' }">
                        {{ props.property.island.name }}<template v-if="props.property.local_area"> · {{ props.property.local_area.name }}</template>
                    </dd>
                    <dt :style="{ color: 'var(--fg-mute)' }">{{ t('properties.property.address') }}</dt>
                    <dd :style="{ margin: 0, color: 'var(--fg)' }">
                        {{ [props.property.address.house_name, props.property.address.plot_name, props.property.address.goalhi, props.property.address.address_line].filter(Boolean).join(', ') || '—' }}
                    </dd>
                    <dt :style="{ color: 'var(--fg-mute)' }">{{ t('properties.property.built') }}</dt>
                    <dd :style="{ margin: 0, color: 'var(--fg)' }">{{ props.property.year_built ?? '—' }}<template v-if="props.property.total_floors"> · {{ t('properties.property.floors', props.property.total_floors) }}</template></dd>
                    <dt :style="{ color: 'var(--fg-mute)' }">{{ t('properties.property.registered_by') }}</dt>
                    <dd :style="{ margin: 0, color: 'var(--fg)' }">{{ props.property.created_by || '—' }} · {{ fmtDate(props.property.created_at) }}</dd>
                </dl>
                <p v-if="props.property.description" :style="{ margin: 0, fontSize: '12px', color: 'var(--fg-dim)', lineHeight: 1.55 }">
                    {{ props.property.description }}
                </p>
            </div>

            <!-- Ownership card -->
            <div class="cmd-card" :style="{ padding: '14px' }">
                <div :style="{ display: 'flex', justifyContent: 'space-between', alignItems: 'baseline' }">
                    <strong class="cmd-uc" :style="{ fontSize: '10.5px', color: 'var(--fg-mute)', letterSpacing: '0.08em' }">
                        {{ t('properties.ownership.title') }}
                    </strong>
                    <span class="cmd-mono" :style="{ fontSize: '12px', color: 'var(--accent)' }">
                        {{ t('properties.ownership.current_sum', props.current_ownership_sum) }}
                    </span>
                </div>
                <div v-if="props.ownerships.length === 0" :style="{ fontSize: '12px', color: 'var(--fg-mute)', marginTop: '8px' }">
                    {{ t('properties.ownership.empty') }}
                </div>
                <div v-else :style="{ display: 'flex', flexDirection: 'column', gap: '8px', marginTop: '10px' }">
                    <div v-for="row in props.ownerships" :key="row.id" :style="{ fontSize: '12.5px' }">
                        <div :style="{ display: 'flex', justifyContent: 'space-between', gap: '10px' }">
                            <span :style="{ color: row.is_current ? 'var(--fg)' : 'var(--fg-mute)' }">{{ row.owner.name || '—' }}</span>
                            <span class="cmd-mono" :style="{ color: row.is_current ? 'var(--accent)' : 'var(--fg-mute)' }">
                                {{ row.ownership_percentage !== null ? `${row.ownership_percentage} %` : t('properties.ownership.undivided') }}
                            </span>
                        </div>
                        <div :style="{ color: 'var(--fg-mute)', fontSize: '10.5px' }">
                            {{ fmtDate(row.valid_from) }} → {{ row.valid_until ? fmtDate(row.valid_until) : t('properties.ownership.present') }}
                            · {{ t(`properties.ownership.verification_${row.verification_status}`) }}
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Units -->
        <div class="cmd-card" :style="{ padding: '14px', marginTop: '14px' }">
            <div :style="{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: '8px' }">
                <strong class="cmd-uc" :style="{ fontSize: '10.5px', color: 'var(--fg-mute)', letterSpacing: '0.08em' }">
                    {{ t('properties.unit.title') }}
                </strong>
                <button v-if="props.can.manage" type="button" :style="primaryStyle" @click="openUnit">{{ t('properties.unit.create') }}</button>
            </div>
            <table v-if="props.units.length > 0" :style="{ width: '100%', borderCollapse: 'collapse' }">
                <thead>
                    <tr>
                        <th :style="thStyle">{{ t('properties.unit.code') }}</th>
                        <th :style="thStyle">{{ t('properties.unit.floor') }}</th>
                        <th :style="thStyle">{{ t('properties.unit.bedrooms') }}</th>
                        <th :style="thStyle">{{ t('properties.unit.bathrooms') }}</th>
                        <th :style="thStyle">{{ t('properties.unit.area') }}</th>
                        <th :style="thStyle">{{ t('properties.unit.furnishing') }}</th>
                        <th :style="thStyle">{{ t('properties.property.status') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="unit in props.units" :key="unit.id">
                        <td :style="tdStyle"><span class="cmd-mono">{{ unit.unit_code }}</span></td>
                        <td :style="tdStyle">{{ unit.floor_number ?? '—' }}</td>
                        <td :style="tdStyle">{{ unit.bedrooms }}</td>
                        <td :style="tdStyle">{{ unit.bathrooms ?? '—' }}</td>
                        <td :style="tdStyle">{{ unit.area_sqm ?? '—' }}</td>
                        <td :style="tdStyle">{{ t(`properties.furnished_${unit.furnished_status}`) }}</td>
                        <td :style="{ ...tdStyle, color: statusColor(unit.operational_status) }">
                            {{ t(`properties.unit_status_${unit.operational_status}`) }}
                        </td>
                    </tr>
                </tbody>
            </table>
            <div v-else :style="{ fontSize: '12px', color: 'var(--fg-mute)' }">{{ t('properties.unit.empty') }}</div>
        </div>

        <!-- Management agreements -->
        <div class="cmd-card" :style="{ padding: '14px', marginTop: '14px' }">
            <strong class="cmd-uc" :style="{ fontSize: '10.5px', color: 'var(--fg-mute)', letterSpacing: '0.08em' }">
                {{ t('properties.agreement.title') }}
            </strong>
            <div v-if="props.agreements.length === 0" :style="{ fontSize: '12px', color: 'var(--fg-mute)', marginTop: '8px' }">
                {{ t('properties.agreement.empty') }}
            </div>
            <div v-else :style="{ display: 'flex', flexDirection: 'column', gap: '8px', marginTop: '10px' }">
                <div v-for="row in props.agreements" :key="row.id" :style="{ fontSize: '12.5px', display: 'flex', gap: '10px', flexWrap: 'wrap', alignItems: 'baseline' }">
                    <span class="cmd-mono" :style="{ color: 'var(--fg)' }">{{ row.agreement_reference }}</span>
                    <span :style="{ color: row.status === 'active' ? 'var(--accent)' : 'var(--fg-mute)' }">{{ t(`properties.agreement.status_${row.status}`) }}</span>
                    <span :style="{ color: 'var(--fg-dim)' }">
                        {{ fmtDate(row.effective_from) }} → {{ row.effective_until ? fmtDate(row.effective_until) : t('properties.ownership.present') }}
                    </span>
                    <span :style="{ color: 'var(--fg-mute)', fontSize: '11.5px' }">
                        <template v-if="row.fee_type === 'percentage'">{{ t('properties.agreement.fee_percentage', { value: row.fee_value }) }}</template>
                        <template v-else-if="row.fee_type === 'fixed_amount'">{{ t('properties.agreement.fee_fixed', { value: row.fee_value }) }}</template>
                        <template v-else>{{ t('properties.agreement.no_fee_terms') }}</template>
                    </span>
                </div>
            </div>
        </div>

        <!-- Gallery media -->
        <div class="cmd-card" :style="{ padding: '14px', marginTop: '14px' }">
            <div :style="{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: '8px' }">
                <strong class="cmd-uc" :style="{ fontSize: '10.5px', color: 'var(--fg-mute)', letterSpacing: '0.08em' }">
                    {{ t('properties.media.title') }}
                </strong>
                <button v-if="props.can.manage" type="button" :style="primaryStyle" @click="openMedia">{{ t('properties.media.attach') }}</button>
            </div>
            <div v-if="props.media.length === 0" :style="{ fontSize: '12px', color: 'var(--fg-mute)' }">
                {{ t('properties.media.empty') }}
            </div>
            <div v-else :style="{ display: 'flex', flexDirection: 'column', gap: '8px' }">
                <div v-for="row in props.media" :key="row.id" :style="{ display: 'flex', alignItems: 'center', gap: '10px', fontSize: '12.5px' }">
                    <span class="cmd-mono" :style="{ color: 'var(--fg-mute)', fontSize: '11px', minWidth: '26px' }">{{ '#' + row.display_order }}</span>
                    <span :style="{ color: 'var(--fg)' }">{{ row.caption || t('properties.media.untitled') }}</span>
                    <span v-if="row.is_primary" :style="{ fontSize: '10.5px', color: 'var(--accent)' }">{{ t('properties.media.primary') }}</span>
                    <template v-if="props.can.manage">
                        <button v-if="!row.is_primary" type="button" :style="{ ...actionStyle, padding: '2px 8px', fontSize: '10.5px' }" @click="setPrimary(row)">
                            {{ t('properties.media.make_primary') }}
                        </button>
                        <button type="button" :style="{ ...actionStyle, padding: '2px 8px', fontSize: '10.5px', color: 'var(--danger, #e5484d)' }" @click="removeMedia(row)">
                            {{ t('properties.media.remove') }}
                        </button>
                    </template>
                </div>
            </div>
            <div :style="{ fontSize: '10.5px', color: 'var(--fg-mute)', marginTop: '10px' }">
                {{ t('properties.media.files_note') }}
            </div>
        </div>
    </div>
</template>
