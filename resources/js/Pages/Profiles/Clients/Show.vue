<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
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

interface ClientDetails {
    id: number;
    user: { id: number; name: string; email: string };
    status: string;
    verified_at: string | null;
    phone_verified: boolean;
    managed_by: string | null;
    identity: { document_type: string; masked_number: string } | null;
    phone: string | null;
    alt_phone: string | null;
    date_of_birth: string | null;
    nationality: string | null;
    household_size: number | null;
    preferred_islands: string | null;
    min_bedrooms: number | null;
    max_bedrooms: number | null;
    furnished: string;
    max_rent_budget: string | null;
    currency: string;
    notes: string | null;
    created_at: string | null;
}

const props = defineProps<{
    client: ClientDetails;
    can_manage: boolean;
    is_self: boolean;
}>();

const infoLabelStyle = { fontSize: '10px', color: 'var(--fg-mute)', letterSpacing: '0.06em', marginBottom: '4px' };
const infoValueStyle = { margin: 0, fontSize: '13px', color: 'var(--fg-dim)', lineHeight: 1.5 };
const sectionTitleStyle = { fontSize: '11px', fontWeight: 600, color: 'var(--fg)', margin: '0 0 10px', letterSpacing: '0.04em' };

const editOpen = ref(false);
const form = useForm({
    phone: props.client.phone ?? '',
    alt_phone: props.client.alt_phone ?? '',
    date_of_birth: props.client.date_of_birth ?? '',
    nationality: props.client.nationality ?? '',
    household_size: props.client.household_size !== null ? String(props.client.household_size) : '',
    preferred_islands: props.client.preferred_islands ?? '',
    min_bedrooms: props.client.min_bedrooms !== null ? String(props.client.min_bedrooms) : '',
    max_bedrooms: props.client.max_bedrooms !== null ? String(props.client.max_bedrooms) : '',
    furnished: props.client.furnished,
    max_rent_budget: props.client.max_rent_budget ?? '',
    currency: props.client.currency,
    notes: props.client.notes ?? '',
});

function openEdit() {
    form.phone = props.client.phone ?? '';
    form.alt_phone = props.client.alt_phone ?? '';
    form.date_of_birth = props.client.date_of_birth ?? '';
    form.nationality = props.client.nationality ?? '';
    form.household_size = props.client.household_size !== null ? String(props.client.household_size) : '';
    form.preferred_islands = props.client.preferred_islands ?? '';
    form.min_bedrooms = props.client.min_bedrooms !== null ? String(props.client.min_bedrooms) : '';
    form.max_bedrooms = props.client.max_bedrooms !== null ? String(props.client.max_bedrooms) : '';
    form.furnished = props.client.furnished;
    form.max_rent_budget = props.client.max_rent_budget ?? '';
    form.currency = props.client.currency;
    form.notes = props.client.notes ?? '';
    form.clearErrors();
    editOpen.value = true;
}

function submitEdit() {
    form.put(workspaceUrl(`/clients/${props.client.id}`), {
        preserveScroll: true,
        onSuccess: () => { editOpen.value = false; },
    });
}

function fmtDate(iso: string | null): string {
    if (!iso) return '—';
    return new Date(iso).toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' });
}

function fmtBudget(): string {
    if (!props.client.max_rent_budget) return '—';
    return `${props.client.max_rent_budget} ${props.client.currency}`;
}

function furnishedLabel(value: string): string {
    if (value === 'furnished') return t('profiles.furnished');
    if (value === 'unfurnished') return t('profiles.unfurnished');
    return t('profiles.furnished_any');
}

// Lifecycle chip colours (Command tokens only).
function statusColor(status: string): string {
    if (status === 'active') return 'var(--accent)';
    if (status === 'blocked') return 'var(--danger, #e5484d)';
    if (status === 'inactive') return 'var(--fg-mute)';
    return 'var(--warning, #f5a524)';
}

// ── Lifecycle actions (Phase R1): verify / block — via ConfirmDialog.
function submitLifecycle(action: 'verify' | 'block') {
    confirm.require({
        group: 'client-show',
        message: t(action === 'verify' ? 'profiles.verify_confirm' : 'profiles.block_confirm'),
        header: t(action === 'verify' ? 'profiles.verify' : 'profiles.block'),
        icon: 'pi pi-exclamation-triangle',
        acceptLabel: t(action === 'verify' ? 'profiles.verify' : 'profiles.block'),
        rejectLabel: t('profiles.cancel'),
        accept: () => router.post(workspaceUrl(`/clients/${props.client.id}/${action}`), {}, { preserveScroll: true }),
    });
}
</script>

<template>
    <div>
        <Head :title="client.user.name" />
        <ConfirmDialog group="client-show" />
        <CommandDialog v-model:visible="editOpen" :title="t('profiles.edit_title_client')" width="520px">
            <form :style="{ display: 'flex', flexDirection: 'column', gap: '12px' }" @submit.prevent="submitEdit">
                <div :style="{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: '10px' }">
                    <Field v-model="form.phone" :label="t('profiles.phone')" :error="form.errors.phone" />
                    <Field v-model="form.alt_phone" :label="t('profiles.alt_phone')" :error="form.errors.alt_phone" />
                    <Field v-model="form.date_of_birth" type="date" :label="t('profiles.date_of_birth')" :error="form.errors.date_of_birth" />
                    <Field v-model="form.nationality" :label="t('profiles.nationality')" :error="form.errors.nationality" />
                    <Field v-model="form.household_size" type="number" :min="1" :label="t('profiles.household_size')" :error="form.errors.household_size" />
                    <Field v-model="form.max_rent_budget" type="number" numeric :label="t('profiles.max_rent_budget')" :error="form.errors.max_rent_budget" />
                    <Field v-model="form.currency" :label="t('profiles.currency')" :error="form.errors.currency" />
                    <div>
                        <label :style="{ display: 'block', fontSize: '10px', color: 'var(--fg-mute)', marginBottom: '6px' }">
                            {{ t('profiles.furnishing') }}
                        </label>
                        <select
                            v-model="form.furnished"
                            :style="{ width: '100%', background: 'var(--panel2)', border: '1px solid var(--border)', borderRadius: '5px', padding: '8px 10px', color: 'var(--fg)', fontSize: '13px' }"
                        >
                            <option value="any">{{ t('profiles.furnished_any') }}</option>
                            <option value="furnished">{{ t('profiles.furnished') }}</option>
                            <option value="unfurnished">{{ t('profiles.unfurnished') }}</option>
                        </select>
                        <div v-if="form.errors.furnished" :style="{ color: 'var(--danger, #e5484d)', fontSize: '11px', marginTop: '4px' }">{{ form.errors.furnished }}</div>
                    </div>
                    <Field v-model="form.min_bedrooms" type="number" numeric :min="0" :label="t('profiles.min_bedrooms')" :error="form.errors.min_bedrooms" />
                    <Field v-model="form.max_bedrooms" type="number" numeric :min="0" :label="t('profiles.max_bedrooms')" :error="form.errors.max_bedrooms" />
                </div>
                <Field v-model="form.preferred_islands" :label="t('profiles.preferred_islands')" :error="form.errors.preferred_islands" />
                <Field v-model="form.notes" :label="t('profiles.notes')" :error="form.errors.notes" />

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

        <PageTitle :title="client.user.name" :subtitle="t('profiles.clients_title')">
            <template #actions>
                <Link
                    :href="workspaceUrl('/clients')"
                    class="cmd-btn"
                    :style="{ textDecoration: 'none' }"
                >{{ t('profiles.back_to_list') }}</Link>
                <button
                    v-if="can_manage && client.status !== 'active'"
                    type="button"
                    :style="{ background: 'var(--accent)', color: 'var(--accent-fg)', border: 'none', padding: '5px 11px', borderRadius: '5px', fontSize: '11.5px', fontWeight: 500, display: 'inline-flex', alignItems: 'center', gap: '5px', cursor: 'pointer', fontFamily: 'inherit' }"
                    @click="submitLifecycle('verify')"
                >
                    {{ t('profiles.verify') }}
                </button>
                <button
                    v-if="can_manage && client.status === 'active'"
                    type="button"
                    :style="{ background: 'transparent', color: 'var(--danger, #e5484d)', border: '1px solid var(--border)', padding: '5px 11px', borderRadius: '5px', fontSize: '11.5px', fontWeight: 500, display: 'inline-flex', alignItems: 'center', gap: '5px', cursor: 'pointer', fontFamily: 'inherit' }"
                    @click="submitLifecycle('block')"
                >
                    {{ t('profiles.block') }}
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
                    <span :style="{ display: 'inline-flex', alignItems: 'center', gap: '5px', fontSize: '12px', color: statusColor(client.status) }">
                        <span :style="{ width: '6px', height: '6px', borderRadius: '50%', background: statusColor(client.status) }" />
                        {{ t(`profiles.status_${client.status}`) }}
                    </span>
                </p>
                <p :style="infoValueStyle"><span :style="infoLabelStyle">{{ t('profiles.email') }}</span><br>{{ client.user.email }}</p>
                <p :style="infoValueStyle"><span :style="infoLabelStyle">{{ t('profiles.phone') }}</span><br>{{ client.phone || '—' }} <span v-if="client.phone_verified" :style="{ color: 'var(--accent)', fontSize: '10.5px' }">✓</span></p>
                <p :style="infoValueStyle"><span :style="infoLabelStyle">{{ t('profiles.alt_phone') }}</span><br>{{ client.alt_phone || '—' }}</p>
                <p :style="infoValueStyle"><span :style="infoLabelStyle">{{ t('profiles.date_of_birth') }}</span><br>{{ fmtDate(client.date_of_birth) }}</p>
                <p :style="infoValueStyle"><span :style="infoLabelStyle">{{ t('profiles.managed_by') }}</span><br>{{ client.managed_by || '—' }}</p>
                <p :style="infoValueStyle"><span :style="infoLabelStyle">{{ t('profiles.verified_at') }}</span><br>{{ fmtDate(client.verified_at) }}</p>
            </div>

            <div class="cmd-card" :style="{ padding: '14px 16px' }">
                <h3 :style="sectionTitleStyle">{{ t('profiles.rental_section') }}</h3>
                <p :style="infoValueStyle"><span :style="infoLabelStyle">{{ t('profiles.nationality') }}</span><br>{{ client.nationality || '—' }}</p>
                <p :style="infoValueStyle"><span :style="infoLabelStyle">{{ t('profiles.household_size') }}</span><br>{{ client.household_size ?? '—' }}</p>
                <p :style="infoValueStyle"><span :style="infoLabelStyle">{{ t('profiles.max_rent_budget') }}</span><br>{{ fmtBudget() }}</p>
                <p :style="infoValueStyle"><span :style="infoLabelStyle">{{ t('profiles.furnishing') }}</span><br>{{ furnishedLabel(client.furnished) }}</p>
                <p :style="infoValueStyle"><span :style="infoLabelStyle">{{ t('profiles.bedrooms_range') }}</span><br>{{ client.min_bedrooms ?? '—' }} – {{ client.max_bedrooms ?? '—' }}</p>
                <p :style="infoValueStyle"><span :style="infoLabelStyle">{{ t('profiles.preferred_islands') }}</span><br>{{ client.preferred_islands || '—' }}</p>
                <p :style="infoValueStyle"><span :style="infoLabelStyle">{{ t('profiles.notes') }}</span><br>{{ client.notes || '—' }}</p>
            </div>

            <div class="cmd-card" :style="{ padding: '14px 16px' }">
                <h3 :style="sectionTitleStyle">{{ t('profiles.identity_section') }}</h3>
                <p :style="infoValueStyle">
                    <span :style="infoLabelStyle">{{ t('profiles.identity_masked') }}</span><br>
                    <span v-if="client.identity" class="cmd-mono">{{ client.identity.masked_number }}</span>
                    <span v-else :style="{ color: 'var(--fg-mute)' }">—</span>
                </p>
                <p v-if="client.identity" :style="infoValueStyle">
                    <span :style="infoLabelStyle">{{ t('profiles.id_type') }}</span><br>{{ client.identity.document_type === 'passport' ? t('profiles.id_passport') : t('profiles.id_national') }}
                </p>
                <p :style="{ fontSize: '10.5px', color: 'var(--fg-mute)', margin: '8px 0 0' }">
                    {{ t('profiles.sensitive_note') }}
                </p>
            </div>
        </div>
    </div>
</template>
