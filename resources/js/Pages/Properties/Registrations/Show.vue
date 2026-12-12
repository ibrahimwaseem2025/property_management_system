<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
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

interface Registration {
    id: number;
    status: string;
    proposed_name: string | null;
    property_type: { id: number; name: string };
    island: { id: number; name: string };
    branch: { id: number; name: string } | null;
    owner: { id: number; name: string | null };
    address: { house_name: string | null; plot_name: string | null; goalhi: string | null; address_details: string | null };
    attributes: {
        room_count: number;
        bathroom_count: number | null;
        furnished_status: string;
        target_monthly_rent: number;
        currency_code: string;
        owner_verified_phone: string | null;
    };
    submitted_at: string | null;
    reviewed_at: string | null;
    rejection_reason: string | null;
    approved_property: { id: number; property_code: string; name: string } | null;
}

interface HistoryRow {
    id: number;
    old_status: string | null;
    new_status: string;
    remarks: string | null;
    changed_by: string | null;
    created_at: string | null;
}

const props = defineProps<{
    registration: Registration;
    history: HistoryRow[];
    can: { manage: boolean; verify: boolean; own: boolean };
}>();

// Owner-side actions (submit / resubmit / withdraw).
const submitForm = useForm({});
function doSubmit() {
    submitForm.post(workspaceUrl(`/property-registrations/${props.registration.id}/submit`), { preserveScroll: true });
}
const withdrawForm = useForm({});
function doWithdraw() {
    withdrawForm.post(workspaceUrl(`/property-registrations/${props.registration.id}/withdraw`), { preserveScroll: true });
}

// Staff lifecycle actions.
const reviewForm = useForm({});
function doReview() {
    reviewForm.post(workspaceUrl(`/property-registrations/${props.registration.id}/review`), { preserveScroll: true });
}
const approveForm = useForm({});
function doApprove() {
    approveForm.post(workspaceUrl(`/property-registrations/${props.registration.id}/approve`), { preserveScroll: true });
}

const rejectOpen = ref(false);
const rejectForm = useForm<{ reason: string }>({ reason: '' });
function openReject() {
    rejectForm.reason = '';
    rejectOpen.value = true;
}
function doReject() {
    rejectForm.post(workspaceUrl(`/property-registrations/${props.registration.id}/reject`), {
        preserveScroll: true,
        onSuccess: () => { rejectOpen.value = false; },
    });
}

const changesOpen = ref(false);
const changesForm = useForm<{ remarks: string }>({ remarks: '' });
function openRequestChanges() {
    changesForm.remarks = '';
    changesOpen.value = true;
}
function doRequestChanges() {
    changesForm.post(workspaceUrl(`/property-registrations/${props.registration.id}/request-changes`), {
        preserveScroll: true,
        onSuccess: () => { changesOpen.value = false; },
    });
}

function fmtDate(iso: string | null): string {
    if (!iso) return '—';
    return new Date(iso).toLocaleString(undefined, { year: 'numeric', month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' });
}

function statusColor(status: string): string {
    if (status === 'approved') return 'var(--accent)';
    if (status === 'rejected' || status === 'withdrawn') return 'var(--danger, #e5484d)';
    if (status === 'draft') return 'var(--fg-mute)';
    return 'var(--warning, #f5a524)';
}

const actionStyle = {
    border: '1px solid var(--border)',
    background: 'transparent',
    color: 'var(--fg)',
    padding: '5px 11px',
    borderRadius: '5px',
    fontSize: '11.5px',
    fontWeight: 500,
    cursor: 'pointer',
    fontFamily: 'inherit',
} as const;

const primaryStyle = {
    ...actionStyle,
    border: 'none',
    background: 'var(--accent)',
    color: 'var(--accent-fg)',
} as const;
</script>

<template>
    <div>
        <Head :title="props.registration.proposed_name || t('properties.registration.untitled')" />

        <CommandDialog v-model:visible="rejectOpen" :title="t('properties.registration.reject_title')" width="420px">
            <form :style="{ display: 'flex', flexDirection: 'column', gap: '12px' }" @submit.prevent="doReject">
                <Field v-model="rejectForm.reason" :label="t('properties.registration.rejection_reason')" :error="rejectForm.errors.reason" />
                <div :style="{ display: 'flex', justifyContent: 'flex-end', gap: '8px' }">
                    <button type="button" class="cmd-btn" @click="rejectOpen = false">{{ t('properties.cancel') }}</button>
                    <button type="submit" :disabled="rejectForm.processing" :style="primaryStyle">{{ t('properties.registration.reject') }}</button>
                </div>
            </form>
        </CommandDialog>

        <CommandDialog v-model:visible="changesOpen" :title="t('properties.registration.changes_title')" width="420px">
            <form :style="{ display: 'flex', flexDirection: 'column', gap: '12px' }" @submit.prevent="doRequestChanges">
                <Field v-model="changesForm.remarks" :label="t('properties.registration.change_remarks')" :error="changesForm.errors.remarks" />
                <div :style="{ display: 'flex', justifyContent: 'flex-end', gap: '8px' }">
                    <button type="button" class="cmd-btn" @click="changesOpen = false">{{ t('properties.cancel') }}</button>
                    <button type="submit" :disabled="changesForm.processing" :style="primaryStyle">{{ t('properties.registration.request_changes') }}</button>
                </div>
            </form>
        </CommandDialog>

        <PageTitle
            :title="props.registration.proposed_name || t('properties.registration.untitled')"
            :subtitle="`${props.registration.property_type.name} · ${props.registration.island.name}`"
        >
            <template #actions>
                <div :style="{ display: 'flex', gap: '6px', flexWrap: 'wrap' }">
                    <!-- Owner actions -->
                    <button
                        v-if="props.can.own && (props.registration.status === 'draft' || props.registration.status === 'changes_requested')"
                        type="button" :disabled="submitForm.processing" :style="primaryStyle" @click="doSubmit"
                    >
                        {{ t('properties.registration.submit') }}
                    </button>
                    <button
                        v-if="props.can.own && ['draft', 'submitted', 'under_review', 'changes_requested'].includes(props.registration.status)"
                        type="button" :disabled="withdrawForm.processing" :style="actionStyle" @click="doWithdraw"
                    >
                        {{ t('properties.registration.withdraw') }}
                    </button>
                    <!-- Staff actions -->
                    <button
                        v-if="props.can.verify && props.registration.status === 'submitted'"
                        type="button" :disabled="reviewForm.processing" :style="actionStyle" @click="doReview"
                    >
                        {{ t('properties.registration.review') }}
                    </button>
                    <button
                        v-if="props.can.verify && props.registration.status === 'under_review'"
                        type="button" :disabled="approveForm.processing" :style="primaryStyle" @click="doApprove"
                    >
                        {{ t('properties.registration.approve') }}
                    </button>
                    <button
                        v-if="props.can.verify && props.registration.status === 'under_review'"
                        type="button" :style="actionStyle" @click="openReject"
                    >
                        {{ t('properties.registration.reject') }}
                    </button>
                    <button
                        v-if="props.can.verify && props.registration.status === 'under_review'"
                        type="button" :style="actionStyle" @click="openRequestChanges"
                    >
                        {{ t('properties.registration.request_changes') }}
                    </button>
                </div>
            </template>
        </PageTitle>

        <div :style="{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(280px, 1fr))', gap: '14px' }">
            <!-- Submission card -->
            <div class="cmd-card" :style="{ padding: '14px', display: 'flex', flexDirection: 'column', gap: '10px' }">
                <div :style="{ display: 'flex', alignItems: 'center', gap: '6px' }">
                    <span :style="{ width: '7px', height: '7px', borderRadius: '50%', background: statusColor(props.registration.status) }" />
                    <span :style="{ fontSize: '12px', color: statusColor(props.registration.status) }">
                        {{ t(`properties.status_${props.registration.status}`) }}
                    </span>
                </div>
                <div v-if="props.registration.approved_property" :style="{ fontSize: '12.5px' }">
                    {{ t('properties.registration.approved_as') }}:
                    <Link
                        :href="workspaceUrl(`/properties/${props.registration.approved_property.id}`)"
                        class="cmd-mono"
                        :style="{ color: 'var(--accent)', textDecoration: 'none' }"
                    >
                        {{ props.registration.approved_property.property_code }}
                    </Link>
                </div>
                <div v-if="props.registration.rejection_reason" :style="{ fontSize: '12.5px', color: 'var(--danger, #e5484d)' }">
                    {{ t('properties.registration.rejection_reason') }}: {{ props.registration.rejection_reason }}
                </div>
                <dl :style="{ display: 'grid', gridTemplateColumns: 'auto 1fr', gap: '5px 14px', margin: 0, fontSize: '12.5px' }">
                    <dt :style="{ color: 'var(--fg-mute)' }">{{ t('properties.registration.owner') }}</dt>
                    <dd :style="{ margin: 0, color: 'var(--fg)' }">{{ props.registration.owner.name || '—' }}</dd>
                    <dt :style="{ color: 'var(--fg-mute)' }">{{ t('properties.registration.branch') }}</dt>
                    <dd :style="{ margin: 0, color: 'var(--fg)' }">{{ props.registration.branch?.name || t('properties.registration.unassigned') }}</dd>
                    <dt :style="{ color: 'var(--fg-mute)' }">{{ t('properties.registration.submitted_at') }}</dt>
                    <dd :style="{ margin: 0, color: 'var(--fg)' }">{{ fmtDate(props.registration.submitted_at) }}</dd>
                    <dt :style="{ color: 'var(--fg-mute)' }">{{ t('properties.registration.reviewed_at') }}</dt>
                    <dd :style="{ margin: 0, color: 'var(--fg)' }">{{ fmtDate(props.registration.reviewed_at) }}</dd>
                </dl>
            </div>

            <!-- Address + attributes card -->
            <div class="cmd-card" :style="{ padding: '14px', display: 'flex', flexDirection: 'column', gap: '10px' }">
                <strong class="cmd-uc" :style="{ fontSize: '10.5px', color: 'var(--fg-mute)', letterSpacing: '0.08em' }">
                    {{ t('properties.registration.address_card') }}
                </strong>
                <div :style="{ fontSize: '12.5px', color: 'var(--fg)', lineHeight: 1.5 }">
                    <div v-if="props.registration.address.house_name">{{ props.registration.address.house_name }}</div>
                    <div v-if="props.registration.address.plot_name">{{ props.registration.address.plot_name }}</div>
                    <div v-if="props.registration.address.goalhi">{{ props.registration.address.goalhi }}</div>
                    <div v-if="props.registration.address.address_details">{{ props.registration.address.address_details }}</div>
                </div>
                <dl :style="{ display: 'grid', gridTemplateColumns: 'auto 1fr', gap: '5px 14px', margin: 0, fontSize: '12.5px' }">
                    <dt :style="{ color: 'var(--fg-mute)' }">{{ t('properties.registration.rooms_short') }}</dt>
                    <dd :style="{ margin: 0, color: 'var(--fg)' }">{{ props.registration.attributes.room_count }}</dd>
                    <dt :style="{ color: 'var(--fg-mute)' }">{{ t('properties.registration.bathrooms') }}</dt>
                    <dd :style="{ margin: 0, color: 'var(--fg)' }">{{ props.registration.attributes.bathroom_count ?? '—' }}</dd>
                    <dt :style="{ color: 'var(--fg-mute)' }">{{ t('properties.registration.furnishing') }}</dt>
                    <dd :style="{ margin: 0, color: 'var(--fg)' }">{{ t(`properties.furnished_${props.registration.attributes.furnished_status}`) }}</dd>
                    <dt :style="{ color: 'var(--fg-mute)' }">{{ t('properties.registration.target_rent') }}</dt>
                    <dd :style="{ margin: 0, color: 'var(--fg)' }" class="cmd-mono">
                        {{ new Intl.NumberFormat(undefined, { maximumFractionDigits: 0 }).format(props.registration.attributes.target_monthly_rent) }}
                        {{ props.registration.attributes.currency_code }}
                    </dd>
                </dl>
            </div>
        </div>

        <!-- History -->
        <div class="cmd-card" :style="{ padding: '14px', marginTop: '14px' }">
            <strong class="cmd-uc" :style="{ fontSize: '10.5px', color: 'var(--fg-mute)', letterSpacing: '0.08em' }">
                {{ t('properties.registration.history') }}
            </strong>
            <div v-if="props.history.length === 0" :style="{ fontSize: '12px', color: 'var(--fg-mute)', marginTop: '8px' }">
                {{ t('properties.registration.no_history') }}
            </div>
            <div v-else :style="{ display: 'flex', flexDirection: 'column', gap: '8px', marginTop: '10px' }">
                <div
                    v-for="row in props.history"
                    :key="row.id"
                    :style="{ display: 'flex', alignItems: 'baseline', gap: '10px', fontSize: '12.5px', flexWrap: 'wrap' }"
                >
                    <span :style="{ color: 'var(--fg-mute)', fontSize: '11px', minWidth: '130px' }">{{ fmtDate(row.created_at) }}</span>
                    <span :style="{ color: 'var(--fg)', fontWeight: 500 }">
                        <template v-if="row.old_status">{{ t(`properties.status_${row.old_status}`) }} → </template>
                        {{ t(`properties.status_${row.new_status}`) }}
                    </span>
                    <span v-if="row.changed_by" :style="{ color: 'var(--fg-mute)', fontSize: '11px' }">{{ row.changed_by }}</span>
                    <span v-if="row.remarks" :style="{ color: 'var(--fg-dim)', fontSize: '11.5px' }">{{ row.remarks }}</span>
                </div>
            </div>
        </div>
    </div>
</template>
