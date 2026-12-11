<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { useConfirm } from 'primevue/useconfirm';
import ConfirmDialog from 'primevue/confirmdialog';
import CommandLayout from '@/Layouts/CommandLayout.vue';
import CommandDialog from '@/Components/Command/Dialog.vue';
import Field from '@/Components/Command/Field.vue';
import PageTitle from '@/Components/Command/PageTitle.vue';
import { useWorkspace } from '@/composables/useWorkspace';

defineOptions({ layout: CommandLayout });

const { t } = useI18n();
const { workspaceUrl } = useWorkspace();
const confirm = useConfirm();

interface OwnerBasic {
    id: number;
    user: { id: number; name: string; email: string };
    status: string;
    verified_at: string | null;
    phone_verified: boolean;
    phone: string | null;
    alt_phone: string | null;
    address: string | null;
    island: string | null;
    created_at: string | null;
}

interface OwnerSensitive {
    id_type: string;
    id_number: string | null;
    id_expiry_date: string | null;
    payout_method: string;
    bank_name: string | null;
    bank_account_number: string | null;
    bank_account_holder: string | null;
    payout_notes: string | null;
}

const props = defineProps<{
    owner: OwnerBasic;
    sensitive: OwnerSensitive | null;
    can_manage: boolean;
    can_view_sensitive: boolean;
    is_self: boolean;
}>();

const infoLabelStyle = { fontSize: '10px', color: 'var(--fg-mute)', letterSpacing: '0.06em', marginBottom: '4px' };
const infoValueStyle = { margin: 0, fontSize: '13px', color: 'var(--fg-dim)', lineHeight: 1.5 };
const sectionTitleStyle = { fontSize: '11px', fontWeight: 600, color: 'var(--fg)', margin: '0 0 10px', letterSpacing: '0.04em' };

// ── Edit dialog: contact fields. Sensitive fields (ID document + payout)
// are edited through the same dialog when the viewer may see them. All keys
// always exist (defaulting to '') so the template typing stays simple; the
// sensitive keys are stripped from the payload when the viewer may not see
// them, so a restricted editor can never blank out protected data.
interface OwnerForm {
    phone: string;
    alt_phone: string;
    address: string;
    island: string;
    id_type: string;
    id_number: string;
    id_expiry_date: string;
    payout_method: string;
    bank_name: string;
    bank_account_number: string;
    bank_account_holder: string;
    payout_notes: string;
}

const editOpen = ref(false);
const form = useForm<OwnerForm>({
    phone: props.owner.phone ?? '',
    alt_phone: props.owner.alt_phone ?? '',
    address: props.owner.address ?? '',
    island: props.owner.island ?? '',
    id_type: props.sensitive?.id_type ?? 'national_id',
    id_number: props.sensitive?.id_number ?? '',
    id_expiry_date: props.sensitive?.id_expiry_date ?? '',
    payout_method: props.sensitive?.payout_method ?? 'bank_transfer',
    bank_name: props.sensitive?.bank_name ?? '',
    bank_account_number: props.sensitive?.bank_account_number ?? '',
    bank_account_holder: props.sensitive?.bank_account_holder ?? '',
    payout_notes: props.sensitive?.payout_notes ?? '',
});

const canEditSensitive = computed(() => props.sensitive !== null);
const SENSITIVE_KEYS = ['id_type', 'id_number', 'id_expiry_date', 'payout_method', 'bank_name', 'bank_account_number', 'bank_account_holder', 'payout_notes'] as const;

function openEdit() {
    form.phone = props.owner.phone ?? '';
    form.alt_phone = props.owner.alt_phone ?? '';
    form.address = props.owner.address ?? '';
    form.island = props.owner.island ?? '';
    form.id_type = props.sensitive?.id_type ?? 'national_id';
    form.id_number = props.sensitive?.id_number ?? '';
    form.id_expiry_date = props.sensitive?.id_expiry_date ?? '';
    form.payout_method = props.sensitive?.payout_method ?? 'bank_transfer';
    form.bank_name = props.sensitive?.bank_name ?? '';
    form.bank_account_number = props.sensitive?.bank_account_number ?? '';
    form.bank_account_holder = props.sensitive?.bank_account_holder ?? '';
    form.payout_notes = props.sensitive?.payout_notes ?? '';
    form.clearErrors();
    editOpen.value = true;
}

function submitEdit() {
    form.transform((data) => {
        if (canEditSensitive.value) return data;
        const allowed = { ...data } as unknown as Record<string, unknown>;
        for (const key of SENSITIVE_KEYS) delete allowed[key];
        return allowed as unknown as OwnerForm;
    });
    form.put(workspaceUrl(`/owners/${props.owner.id}`), {
        preserveScroll: true,
        onSuccess: () => { editOpen.value = false; },
    });
}

function fmtDate(iso: string | null): string {
    if (!iso) return '—';
    return new Date(iso).toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' });
}

// Lifecycle chip colours (Command tokens only).
function statusColor(status: string): string {
    if (status === 'active') return 'var(--accent)';
    if (status === 'suspended') return 'var(--danger, #e5484d)';
    return 'var(--warning, #f5a524)';
}

// ── Lifecycle actions (Phase R1): verify / suspend, then soft delete —
// through the kit's ConfirmDialog (never window.confirm).
function submitLifecycle(action: 'verify' | 'suspend') {
    confirm.require({
        group: 'owner-show',
        message: t(action === 'verify' ? 'profiles.verify_confirm' : 'profiles.suspend_confirm'),
        header: t(action === 'verify' ? 'profiles.verify' : 'profiles.suspend'),
        icon: 'pi pi-exclamation-triangle',
        acceptLabel: t(action === 'verify' ? 'profiles.verify' : 'profiles.suspend'),
        rejectLabel: t('profiles.cancel'),
        accept: () => router.post(workspaceUrl(`/owners/${props.owner.id}/${action}`), {}, { preserveScroll: true }),
    });
}

function submitDelete() {
    confirm.require({
        group: 'owner-show',
        message: t('profiles.delete_confirm'),
        header: t('profiles.delete_profile'),
        icon: 'pi pi-exclamation-triangle',
        acceptLabel: t('profiles.delete_profile'),
        rejectLabel: t('profiles.cancel'),
        acceptProps: { severity: 'danger' },
        accept: () => router.delete(workspaceUrl(`/owners/${props.owner.id}`), { preserveScroll: true }),
    });
}
</script>

<template>
    <div>
        <Head :title="owner.user.name" />
        <ConfirmDialog group="owner-show" />
        <CommandDialog v-model:visible="editOpen" :title="t('profiles.edit_title')" width="520px">
            <form :style="{ display: 'flex', flexDirection: 'column', gap: '12px' }" @submit.prevent="submitEdit">
                <div :style="{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: '10px' }">
                    <Field v-model="form.phone" :label="t('profiles.phone')" :error="form.errors.phone" />
                    <Field v-model="form.alt_phone" :label="t('profiles.alt_phone')" :error="form.errors.alt_phone" />
                </div>
                <Field v-model="form.island" :label="t('profiles.island')" :error="form.errors.island" />
                <Field v-model="form.address" :label="t('profiles.address')" :error="form.errors.address" />

                <template v-if="canEditSensitive">
                    <div :style="{ borderTop: '1px solid var(--border)', paddingTop: '10px' }">
                        <h3 :style="sectionTitleStyle">{{ t('profiles.sensitive_section') }}</h3>
                        <div :style="{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: '10px' }">
                            <div>
                                <label :style="{ display: 'block', fontSize: '10px', color: 'var(--fg-mute)', marginBottom: '6px' }">
                                    {{ t('profiles.id_type') }}
                                </label>
                                <select
                                    v-model="form.id_type"
                                    :style="{ width: '100%', background: 'var(--panel2)', border: '1px solid var(--border)', borderRadius: '5px', padding: '8px 10px', color: 'var(--fg)', fontSize: '13px' }"
                                >
                                    <option value="national_id">{{ t('profiles.id_national') }}</option>
                                    <option value="passport">{{ t('profiles.id_passport') }}</option>
                                </select>
                                <div v-if="form.errors.id_type" :style="{ color: 'var(--danger, #e5484d)', fontSize: '11px', marginTop: '4px' }">{{ form.errors.id_type }}</div>
                            </div>
                            <Field v-model="form.id_number" :label="t('profiles.id_number')" :error="form.errors.id_number" />
                            <Field v-model="form.id_expiry_date" type="date" :label="t('profiles.id_expiry')" :error="form.errors.id_expiry_date" />
                            <div>
                                <label :style="{ display: 'block', fontSize: '10px', color: 'var(--fg-mute)', marginBottom: '6px' }">
                                    {{ t('profiles.payout_method') }}
                                </label>
                                <select
                                    v-model="form.payout_method"
                                    :style="{ width: '100%', background: 'var(--panel2)', border: '1px solid var(--border)', borderRadius: '5px', padding: '8px 10px', color: 'var(--fg)', fontSize: '13px' }"
                                >
                                    <option value="bank_transfer">{{ t('profiles.payout_bank') }}</option>
                                    <option value="cash">{{ t('profiles.payout_cash') }}</option>
                                </select>
                                <div v-if="form.errors.payout_method" :style="{ color: 'var(--danger, #e5484d)', fontSize: '11px', marginTop: '4px' }">{{ form.errors.payout_method }}</div>
                            </div>
                            <Field v-model="form.bank_name" :label="t('profiles.bank_name')" :error="form.errors.bank_name" />
                            <Field v-model="form.bank_account_number" :label="t('profiles.bank_account_number')" :error="form.errors.bank_account_number" />
                            <Field v-model="form.bank_account_holder" :label="t('profiles.bank_account_holder')" :error="form.errors.bank_account_holder" />
                        </div>
                        <Field v-model="form.payout_notes" :label="t('profiles.payout_notes')" :error="form.errors.payout_notes" />
                        <p :style="{ fontSize: '10.5px', color: 'var(--fg-mute)', margin: '8px 0 0' }">
                            {{ t('profiles.sensitive_note') }}
                        </p>
                    </div>
                </template>

                <div :style="{ display: 'flex', justifyContent: 'flex-end', gap: '8px' }">
                    <button type="button" class="cmd-btn" @click="editOpen = false">{{ t('profiles.cancel') }}</button>
                    <button
                        type="submit"
                        :disabled="form.processing"
                        :style="{ background: 'var(--accent)', color: 'var(--accent-fg)', border: 'none', padding: '6px 14px', borderRadius: '5px', fontSize: '12px', fontWeight: 500, cursor: 'pointer', fontFamily: 'inherit', opacity: form.processing ? 0.6 : 1 }"
                    >
                        {{ t('profiles.save') }}
                    </button>
                </div>
            </form>
        </CommandDialog>

        <PageTitle :title="owner.user.name" :subtitle="t('profiles.owners_title')">
            <template #actions>
                <Link
                    :href="workspaceUrl('/owners')"
                    class="cmd-btn"
                    :style="{ textDecoration: 'none' }"
                >{{ t('profiles.back_to_list') }}</Link>
                <button
                    v-if="can_manage && owner.status !== 'active'"
                    type="button"
                    :style="{ background: 'var(--accent)', color: 'var(--accent-fg)', border: 'none', padding: '5px 11px', borderRadius: '5px', fontSize: '11.5px', fontWeight: 500, display: 'inline-flex', alignItems: 'center', gap: '5px', cursor: 'pointer', fontFamily: 'inherit' }"
                    @click="submitLifecycle('verify')"
                >
                    {{ t('profiles.verify') }}
                </button>
                <button
                    v-if="can_manage && owner.status === 'active'"
                    type="button"
                    :style="{ background: 'transparent', color: 'var(--warning, #f5a524)', border: '1px solid var(--border)', padding: '5px 11px', borderRadius: '5px', fontSize: '11.5px', fontWeight: 500, display: 'inline-flex', alignItems: 'center', gap: '5px', cursor: 'pointer', fontFamily: 'inherit' }"
                    @click="submitLifecycle('suspend')"
                >
                    {{ t('profiles.suspend') }}
                </button>
                <button
                    v-if="can_manage"
                    type="button"
                    :style="{ background: 'transparent', color: 'var(--danger, #e5484d)', border: '1px solid var(--border)', padding: '5px 11px', borderRadius: '5px', fontSize: '11.5px', fontWeight: 500, display: 'inline-flex', alignItems: 'center', gap: '5px', cursor: 'pointer', fontFamily: 'inherit' }"
                    @click="submitDelete"
                >
                    {{ t('profiles.delete_profile') }}
                </button>
                <button
                    v-if="can_manage"
                    type="button"
                    :style="{ background: 'var(--accent)', color: 'var(--accent-fg)', border: 'none', padding: '5px 11px', borderRadius: '5px', fontSize: '11.5px', fontWeight: 500, display: 'inline-flex', alignItems: 'center', gap: '5px', cursor: 'pointer', fontFamily: 'inherit' }"
                    @click="openEdit"
                >
                    {{ t('profiles.edit') }}
                </button>
            </template>
        </PageTitle>

        <div :style="{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(280px, 1fr))', gap: '12px' }">
            <div class="cmd-card" :style="{ padding: '14px 16px' }">
                <h3 :style="sectionTitleStyle">{{ t('profiles.contact_section') }}</h3>
                <p :style="infoValueStyle">
                    <span :style="infoLabelStyle">{{ t('profiles.status') }}</span><br>
                    <span :style="{ display: 'inline-flex', alignItems: 'center', gap: '5px', fontSize: '12px', color: statusColor(owner.status) }">
                        <span :style="{ width: '6px', height: '6px', borderRadius: '50%', background: statusColor(owner.status) }" />
                        {{ t(`profiles.status_${owner.status}`) }}
                    </span>
                </p>
                <p :style="infoValueStyle"><span :style="infoLabelStyle">{{ t('profiles.email') }}</span><br>{{ owner.user.email }}</p>
                <p :style="infoValueStyle"><span :style="infoLabelStyle">{{ t('profiles.phone') }}</span><br>{{ owner.phone || '—' }} <span v-if="owner.phone_verified" :style="{ color: 'var(--accent)', fontSize: '10.5px' }">✓</span></p>
                <p :style="infoValueStyle"><span :style="infoLabelStyle">{{ t('profiles.alt_phone') }}</span><br>{{ owner.alt_phone || '—' }}</p>
                <p :style="infoValueStyle"><span :style="infoLabelStyle">{{ t('profiles.island') }}</span><br>{{ owner.island || '—' }}</p>
                <p :style="infoValueStyle"><span :style="infoLabelStyle">{{ t('profiles.address') }}</span><br>{{ owner.address || '—' }}</p>
                <p :style="infoValueStyle"><span :style="infoLabelStyle">{{ t('profiles.verified_at') }}</span><br>{{ fmtDate(owner.verified_at) }}</p>
            </div>

            <div class="cmd-card" :style="{ padding: '14px 16px' }">
                <h3 :style="sectionTitleStyle">{{ t('profiles.sensitive_section') }}</h3>
                <div v-if="sensitive">
                    <p :style="infoValueStyle"><span :style="infoLabelStyle">{{ t('profiles.id_type') }}</span><br>{{ sensitive.id_type === 'passport' ? t('profiles.id_passport') : t('profiles.id_national') }}</p>
                    <p :style="infoValueStyle"><span :style="infoLabelStyle">{{ t('profiles.id_number') }}</span><br>{{ sensitive.id_number || '—' }}</p>
                    <p :style="infoValueStyle"><span :style="infoLabelStyle">{{ t('profiles.id_expiry') }}</span><br>{{ fmtDate(sensitive.id_expiry_date) }}</p>
                    <p :style="infoValueStyle"><span :style="infoLabelStyle">{{ t('profiles.payout_method') }}</span><br>{{ sensitive.payout_method === 'cash' ? t('profiles.payout_cash') : t('profiles.payout_bank') }}</p>
                    <p v-if="sensitive.payout_method === 'bank_transfer'" :style="infoValueStyle">
                        <span :style="infoLabelStyle">{{ t('profiles.bank_account_number') }}</span><br>{{ sensitive.bank_account_number || '—' }}<br>
                        <span :style="infoLabelStyle">{{ t('profiles.bank_name') }}</span><br>{{ sensitive.bank_name || '—' }}<br>
                        <span :style="infoLabelStyle">{{ t('profiles.bank_account_holder') }}</span><br>{{ sensitive.bank_account_holder || '—' }}
                    </p>
                    <p :style="infoValueStyle"><span :style="infoLabelStyle">{{ t('profiles.payout_notes') }}</span><br>{{ sensitive.payout_notes || '—' }}</p>
                </div>
                <p v-else :style="{ fontSize: '12.5px', color: 'var(--fg-mute)' }">
                    {{ t('profiles.sensitive_hidden') }}
                </p>
            </div>
        </div>
    </div>
</template>
