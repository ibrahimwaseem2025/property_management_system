<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { useConfirm } from 'primevue/useconfirm';
import ConfirmDialog from 'primevue/confirmdialog';
import CommandLayout from '@/Layouts/CommandLayout.vue';
import CommandDialog from '@/Components/Command/Dialog.vue';
import CmdButton from '@/Components/Command/Button.vue';
import Field from '@/Components/Command/Field.vue';
import Icon, { type IconName } from '@/Components/Command/Icon.vue';
import Tabs from '@/Components/Command/Tabs.vue';
import { useWorkspace } from '@/composables/useWorkspace';
import { useModuleFeatures } from '@/composables/useModuleFeatures';
import { relativeTime, absoluteTime } from '@/utils/time';

defineOptions({ layout: CommandLayout });

interface BranchDetails {
    id: number;
    name: string;
    slug: string;
    address: string | null;
    is_active: boolean;
    created_at: string | null;
    manager: { id: number; name: string; email: string } | null;
}

interface StaffRow {
    id: number;
    name: string;
    email: string;
    assigned_at: string | null;
}

interface UserOption {
    id: number;
    name: string;
    email: string;
}

interface ActivityRow {
    id: number;
    event: string | null;
    description: string | null;
    created_at: string | null;
    causer: { id: number; name: string | null } | null;
}

const props = defineProps<{
    branch: BranchDetails;
    staff: StaffRow[];
    available_users: UserOption[];
    activities: ActivityRow[];
    can_manage: boolean;
}>();

const { t, locale } = useI18n();
const { workspaceUrl } = useWorkspace();
const confirm = useConfirm();

// The Log is composable — an admin can toggle it per module / workspace.
const { logEnabled } = useModuleFeatures('branch');

// ── Tabs: Details (default) + Log (when enabled).
const tabs = computed<{ key: string; label: string; icon?: IconName }[]>(() => [
    { key: 'details', label: t('branch.tab_details'), icon: 'workspace' as IconName },
    ...(logEnabled.value ? [{ key: 'activity', label: t('branch.tab_log'), icon: 'log' as IconName }] : []),
]);
function initialTab(): string {
    if (typeof window !== 'undefined') {
        const tab = new URLSearchParams(window.location.search).get('tab');
        if (tab && tabs.value.some((x) => x.key === tab)) return tab;
    }
    return 'details';
}
const activeTab = ref<string>(initialTab());

const infoLabelStyle = { fontSize: '10px', color: 'var(--fg-mute)', letterSpacing: '0.06em', marginBottom: '4px' };
const infoValueStyle = { margin: 0, fontSize: '13px', color: 'var(--fg-dim)', lineHeight: 1.5 };
const inputStyle = { width: '100%', background: 'var(--panel2)', border: '1px solid var(--border)', borderRadius: '5px', padding: '8px 10px', color: 'var(--fg)', fontSize: '13px', outline: 'none', fontFamily: 'inherit' };

function initials(name: string | null): string {
    if (!name) return '';
    const parts = name.trim().split(/\s+/);
    return ((parts[0]?.[0] ?? '') + (parts[1]?.[0] ?? '')).toUpperCase();
}
function avatarColor(name: string | null): string {
    let h = 0;
    for (const ch of name ?? 'system') h = (h * 31 + ch.charCodeAt(0)) % 360;
    return `hsl(${h}, 42%, 46%)`;
}
function relTime(iso: string | null): string {
    return relativeTime(iso, locale.value);
}
function absTime(iso: string | null): string {
    return absoluteTime(iso, locale.value);
}

// ── Edit dialog.
const editOpen = ref(false);
const form = useForm<{ name: string; address: string; is_active: boolean }>({
    name: props.branch.name,
    address: props.branch.address ?? '',
    is_active: props.branch.is_active,
});

function openEdit() {
    form.name = props.branch.name;
    form.address = props.branch.address ?? '';
    form.is_active = props.branch.is_active;
    form.clearErrors();
    editOpen.value = true;
}
function submitEdit() {
    form.put(workspaceUrl(`/branches/${props.branch.id}`), {
        preserveScroll: true,
        onSuccess: () => { editOpen.value = false; },
    });
}

// ── Lifecycle actions.
function confirmArchive() {
    confirm.require({
        group: 'branch-show',
        message: t('branch.confirm_archive', { name: props.branch.name }),
        header: t('branch.archive'),
        icon: 'pi pi-exclamation-triangle',
        acceptLabel: t('branch.archive'),
        rejectLabel: t('common.cancel'),
        accept: () => router.patch(workspaceUrl(`/branches/${props.branch.id}/archive`)),
    });
}
function activate() {
    router.patch(workspaceUrl(`/branches/${props.branch.id}/activate`), { preserveScroll: true });
}
function confirmDelete() {
    confirm.require({
        group: 'branch-show',
        message: t('branch.confirm_delete', { name: props.branch.name }),
        header: t('branch.delete'),
        icon: 'pi pi-exclamation-triangle',
        acceptLabel: t('branch.delete'),
        rejectLabel: t('common.cancel'),
        acceptProps: { severity: 'danger' },
        accept: () => router.delete(workspaceUrl(`/branches/${props.branch.id}`)),
    });
}

// ── Staff assignment.
const addUserId = ref<number | null>(null);
const addForm = useForm<{ user_id: number | null }>({ user_id: null });

function submitAddStaff() {
    if (addUserId.value === null) return;
    addForm.user_id = addUserId.value;
    addForm.post(workspaceUrl(`/branches/${props.branch.id}/staff`), {
        preserveScroll: true,
        onSuccess: () => {
            addUserId.value = null;
            addForm.reset();
        },
    });
}

function confirmRemoveStaff(member: StaffRow) {
    confirm.require({
        group: 'branch-show',
        message: t('branch.confirm_remove_staff', { name: member.name }),
        header: t('branch.remove_staff'),
        icon: 'pi pi-exclamation-triangle',
        acceptLabel: t('branch.remove_staff'),
        rejectLabel: t('common.cancel'),
        acceptProps: { severity: 'danger' },
        accept: () => router.delete(workspaceUrl(`/branches/${props.branch.id}/staff/${member.id}`), { preserveScroll: true }),
    });
}

// ── Manager.
const managerId = ref<number | null>(props.branch.manager?.id ?? null);
const managerForm = useForm<{ manager_id: number | null }>({ manager_id: null });

function submitManager() {
    managerForm.manager_id = managerId.value;
    managerForm.patch(workspaceUrl(`/branches/${props.branch.id}/manager`), {
        preserveScroll: true,
        onSuccess: () => { managerForm.reset(); },
    });
}
function clearManager() {
    managerForm.manager_id = null;
    managerForm.patch(workspaceUrl(`/branches/${props.branch.id}/manager`), {
        preserveScroll: true,
        onSuccess: () => {
            managerId.value = null;
            managerForm.reset();
        },
    });
}

function activityLabel(a: ActivityRow): string {
    if (a.event === 'created') return t('branch.activity_created');
    if (a.event === 'deleted') return t('branch.activity_deleted');
    return t('branch.activity_updated');
}
</script>

<template>
    <div>
        <Head :title="branch.name" />
        <ConfirmDialog group="branch-show" />

        <div :style="{ display: 'flex', justifyContent: 'space-between', alignItems: 'flex-start', gap: '12px', marginBottom: '14px' }">
            <Link
                :href="workspaceUrl('/branches')"
                :style="{ fontSize: '11.5px', color: 'var(--fg-dim)', textDecoration: 'none', display: 'inline-flex', alignItems: 'center', gap: '5px' }"
            >
                <Icon name="chevR" :size="10" :style="{ transform: 'rotate(180deg)' }" />
                {{ t('branch.back_to_list') }}
            </Link>
            <div v-if="can_manage" :style="{ display: 'flex', gap: '6px' }">
                <CmdButton variant="ghost" size="sm" @click="openEdit">
                    <template #icon><Icon name="edit" :size="12" /></template>
                    {{ t('common.edit') }}
                </CmdButton>
                <CmdButton v-if="branch.is_active" variant="ghost" size="sm" @click="confirmArchive">
                    <template #icon><Icon name="restore" :size="12" :style="{ transform: 'rotate(180deg)' }" /></template>
                    {{ t('branch.archive') }}
                </CmdButton>
                <CmdButton v-else variant="ghost" size="sm" @click="activate">
                    <template #icon><Icon name="restore" :size="12" /></template>
                    {{ t('branch.activate') }}
                </CmdButton>
                <CmdButton variant="danger" size="sm" @click="confirmDelete">
                    <template #icon><Icon name="trash" :size="12" /></template>
                    {{ t('branch.delete') }}
                </CmdButton>
            </div>
        </div>

        <div :style="{ display: 'flex', alignItems: 'center', gap: '12px', margin: '0 0 16px' }">
            <h1 :style="{ margin: 0, fontSize: '22px', fontWeight: 600, letterSpacing: '-0.01em', color: 'var(--fg)' }">{{ branch.name }}</h1>
            <span
                :style="{ display: 'inline-flex', alignItems: 'center', gap: '5px', fontSize: '11.5px', color: branch.is_active ? 'var(--accent)' : 'var(--fg-mute)' }"
            >
                <span :style="{ width: '6px', height: '6px', borderRadius: '50%', background: branch.is_active ? 'var(--accent)' : 'var(--fg-mute)' }" />
                {{ branch.is_active ? t('branch.active') : t('branch.archived') }}
            </span>
        </div>

        <Tabs v-model="activeTab" :tabs="tabs" />

        <!-- Details tab -->
        <div v-show="activeTab === 'details'">
            <!-- Branch facts + manager -->
            <div :style="{ display: 'flex', flexWrap: 'wrap', gap: '14px', marginBottom: '14px' }">
                <div class="cmd-card" :style="{ padding: '18px 20px', flex: '1 1 260px' }">
                    <div class="cmd-mono cmd-uc" :style="{ ...infoLabelStyle, marginBottom: '12px' }">{{ t('branch.tab_details') }}</div>
                    <div :style="{ display: 'flex', flexDirection: 'column', gap: '10px' }">
                        <div>
                            <div class="cmd-mono cmd-uc" :style="infoLabelStyle">{{ t('branch.slug') }}</div>
                            <p class="cmd-mono" :style="infoValueStyle">{{ branch.slug }}</p>
                        </div>
                        <div>
                            <div class="cmd-mono cmd-uc" :style="infoLabelStyle">{{ t('branch.address') }}</div>
                            <p :style="infoValueStyle">{{ branch.address || '—' }}</p>
                        </div>
                        <div>
                            <div class="cmd-mono cmd-uc" :style="infoLabelStyle">{{ t('branch.created_at') }}</div>
                            <p :style="infoValueStyle" :title="absTime(branch.created_at)">{{ relTime(branch.created_at) }}</p>
                        </div>
                    </div>
                </div>

                <div class="cmd-card" :style="{ padding: '18px 20px', flex: '1 1 260px' }">
                    <div class="cmd-mono cmd-uc" :style="{ ...infoLabelStyle, marginBottom: '12px' }">{{ t('branch.manager') }}</div>
                    <div v-if="branch.manager" :style="{ display: 'flex', alignItems: 'center', gap: '10px', marginBottom: can_manage ? '12px' : '0' }">
                        <span
                            :style="{ width: '32px', height: '32px', borderRadius: '50%', background: avatarColor(branch.manager.name), color: 'var(--accent-fg)', display: 'inline-flex', alignItems: 'center', justifyContent: 'center', fontSize: '12px', fontWeight: 600, flexShrink: 0 }"
                        >{{ initials(branch.manager.name) }}</span>
                        <span :style="{ display: 'flex', flexDirection: 'column', minWidth: 0 }">
                            <span :style="{ fontSize: '13px', color: 'var(--fg)' }">{{ branch.manager.name }}</span>
                            <span :style="{ fontSize: '11.5px', color: 'var(--fg-mute)', overflow: 'hidden', textOverflow: 'ellipsis' }">{{ branch.manager.email }}</span>
                        </span>
                    </div>
                    <p v-else :style="{ ...infoValueStyle, marginBottom: can_manage ? '12px' : '0' }">{{ t('branch.no_manager') }}</p>

                    <template v-if="can_manage && staff.length">
                        <div class="cmd-mono cmd-uc" :style="infoLabelStyle">{{ t('branch.set_manager') }}</div>
                        <div :style="{ display: 'flex', gap: '6px', alignItems: 'stretch' }">
                            <select v-model="managerId" :style="inputStyle" :aria-label="t('branch.set_manager')">
                                <option :value="null" disabled>{{ t('branch.manager_placeholder') }}</option>
                                <option v-for="member in staff" :key="member.id" :value="member.id">{{ member.name }}</option>
                            </select>
                            <CmdButton variant="primary" size="sm" :loading="managerForm.processing" @click="submitManager">
                                <Icon name="check" :size="12" />
                            </CmdButton>
                            <CmdButton v-if="branch.manager" variant="ghost" size="sm" :title="t('branch.clear_manager')" @click="clearManager">
                                <Icon name="x" :size="12" />
                            </CmdButton>
                        </div>
                    </template>
                </div>
            </div>

            <!-- Staff -->
            <div class="cmd-card" :style="{ padding: '18px 20px' }">
                <div :style="{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: '12px', marginBottom: '12px', flexWrap: 'wrap' }">
                    <div class="cmd-mono cmd-uc" :style="{ fontSize: '10px', color: 'var(--fg-mute)', letterSpacing: '0.06em' }">
                        {{ t('branch.staff_section', { count: staff.length }) }}
                    </div>
                    <div v-if="can_manage && available_users.length" :style="{ display: 'flex', gap: '6px', alignItems: 'stretch' }">
                        <select v-model="addUserId" :style="{ ...inputStyle, minWidth: '220px' }" :aria-label="t('branch.add_staff')">
                            <option :value="null" disabled>{{ t('branch.staff_placeholder') }}</option>
                            <option v-for="user in available_users" :key="user.id" :value="user.id">{{ user.name }} ({{ user.email }})</option>
                        </select>
                        <CmdButton variant="primary" size="sm" :loading="addForm.processing" @click="submitAddStaff">
                            <template #icon><Icon name="plus" :size="12" /></template>
                            {{ t('branch.add_staff') }}
                        </CmdButton>
                    </div>
                </div>

                <p v-if="!staff.length" :style="{ margin: 0, fontSize: '13px', color: 'var(--fg-mute)' }">{{ t('branch.no_staff') }}</p>
                <div v-else :style="{ display: 'flex', flexDirection: 'column' }">
                    <div
                        v-for="member in staff"
                        :key="member.id"
                        :style="{ display: 'flex', alignItems: 'center', gap: '10px', padding: '8px 0', borderTop: '1px solid var(--border)' }"
                    >
                        <span
                            :style="{ width: '28px', height: '28px', borderRadius: '50%', background: avatarColor(member.name), color: 'var(--accent-fg)', display: 'inline-flex', alignItems: 'center', justifyContent: 'center', fontSize: '11px', fontWeight: 600, flexShrink: 0 }"
                        >{{ initials(member.name) }}</span>
                        <span :style="{ flex: 1, minWidth: 0, display: 'flex', flexDirection: 'column' }">
                            <span :style="{ fontSize: '13px', color: 'var(--fg)' }">
                                {{ member.name }}
                                <span
                                    v-if="branch.manager?.id === member.id"
                                    class="cmd-mono cmd-uc"
                                    :style="{ marginLeft: '6px', fontSize: '9.5px', color: 'var(--accent)', border: '1px solid var(--accent-border)', borderRadius: '4px', padding: '1px 5px' }"
                                >{{ t('branch.manager_badge') }}</span>
                            </span>
                            <span :style="{ fontSize: '11.5px', color: 'var(--fg-mute)', overflow: 'hidden', textOverflow: 'ellipsis' }">{{ member.email }}</span>
                        </span>
                        <span :style="{ fontSize: '11px', color: 'var(--fg-mute)', flexShrink: 0 }" :title="absTime(member.assigned_at)">
                            {{ t('branch.assigned_at') }} {{ relTime(member.assigned_at) }}
                        </span>
                        <button
                            v-if="can_manage"
                            type="button"
                            class="cmd-menu-item"
                            :style="{ ...{ padding: '4px 8px', borderRadius: '5px', fontSize: '11.5px', color: 'var(--danger)', border: '1px solid transparent' } }"
                            @click="confirmRemoveStaff(member)"
                        >{{ t('branch.remove_staff') }}</button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Log tab -->
        <div v-if="logEnabled" v-show="activeTab === 'activity'">
            <div v-if="!activities.length" class="cmd-card" :style="{ padding: '44px 16px', textAlign: 'center' }">
                <i class="pi pi-history" :style="{ fontSize: '24px', color: 'var(--fg-mute)' }" />
                <p :style="{ margin: '12px 0 0', fontSize: '13px', color: 'var(--fg-mute)' }">{{ t('branch.activity_empty') }}</p>
            </div>
            <div v-else class="cmd-card" :style="{ padding: '20px 22px' }">
                <div v-for="(a, idx) in activities" :key="a.id" :style="{ display: 'flex', gap: '13px' }">
                    <div :style="{ display: 'flex', flexDirection: 'column', alignItems: 'center', flexShrink: 0 }">
                        <span
                            :style="{ width: '30px', height: '30px', borderRadius: '50%', background: a.causer ? avatarColor(a.causer.name) : 'var(--panel2)', color: 'var(--accent-fg)', display: 'inline-flex', alignItems: 'center', justifyContent: 'center', fontSize: '11px', fontWeight: 600 }"
                        >
                            <template v-if="a.causer">{{ initials(a.causer.name) }}</template>
                            <Icon v-else name="cog" :size="13" :style="{ color: 'var(--fg-mute)' }" />
                        </span>
                        <span v-if="idx < activities.length - 1" :style="{ flex: 1, width: '2px', background: 'var(--border)', minHeight: '12px', marginTop: '4px' }" />
                    </div>
                    <div :style="{ flex: 1, minWidth: 0, paddingBottom: idx < activities.length - 1 ? '16px' : '0' }">
                        <div :style="{ fontSize: '13px', color: 'var(--fg)', lineHeight: 1.45 }">
                            <strong v-if="a.causer">{{ a.causer.name }}</strong>
                            <strong v-else>{{ t('branch.activity_system') }}</strong>
                            {{ ' ' }}{{ activityLabel(a) }}
                        </div>
                        <div :style="{ fontSize: '11.5px', color: 'var(--fg-mute)', marginTop: '3px' }" :title="absTime(a.created_at)">
                            {{ relTime(a.created_at) }}
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Edit dialog -->
        <CommandDialog v-model:visible="editOpen" :title="t('branch.edit')" width="480px">
            <form @submit.prevent="submitEdit" :style="{ display: 'flex', flexDirection: 'column', gap: '12px' }">
                <Field v-model="form.name" :label="t('branch.name')" :error="form.errors.name" required autofocus />
                <div>
                    <label class="cmd-mono cmd-uc" :style="{ display: 'block', fontSize: '10px', color: 'var(--fg-mute)', marginBottom: '6px', letterSpacing: '0.06em', fontWeight: 500 }">{{ t('branch.address') }}</label>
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
                <CmdButton variant="ghost" size="sm" @click="editOpen = false">{{ t('common.cancel') }}</CmdButton>
                <CmdButton variant="primary" size="sm" :loading="form.processing" @click="submitEdit">
                    <template #icon><Icon name="disk" :size="12" /></template>
                    {{ t('common.save') }}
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
