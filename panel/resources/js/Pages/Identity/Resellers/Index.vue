<script setup lang="ts">
import { computed, ref } from 'vue';
import { Head, useForm } from '@inertiajs/vue3';
import UiPageHeader from '@shared/Ui/UiPageHeader.vue';
import UiCard from '@shared/Ui/UiCard.vue';
import UiButton from '@shared/Ui/UiButton.vue';
import UiBadge from '@shared/Ui/UiBadge.vue';
import UiModal from '@shared/Ui/UiModal.vue';
import UiInput from '@shared/Ui/UiInput.vue';
import UiSelect from '@shared/Ui/UiSelect.vue';
import UiToggle from '@shared/Ui/UiToggle.vue';
import { Shield, Users, Sliders, ArrowRightLeft, Plus, Pencil } from '@lucide/vue';

interface ResellerItem {
    id: number;
    username: string;
    name: string;
    email: string;
    status: string;
    package_name: string | null;
    child_users_count: number;
    profile: {
        id: number;
        acl_profile_id: number | null;
        acl_profile_name: string | null;
        permission_overrides: { grant: string[]; revoke: string[] };
        allowed_features: Record<string, boolean>;
        max_users: number | null;
        max_disk_mb: number | null;
        max_bandwidth_mb: number | null;
        allow_overselling: boolean;
    } | null;
    usage: {
        users_count: number;
        allocated_disk_mb: number;
        allocated_bandwidth_mb: number;
        actual_disk_mb: number;
        actual_bandwidth_mb: number;
    };
}

interface AclProfileItem {
    id: number;
    name: string;
    slug: string;
    description: string | null;
    permissions: string[];
    is_system: boolean;
    reseller_profiles_count: number;
}

const props = defineProps<{
    resellers: ResellerItem[];
    eligibleUsers: Array<{ id: number; username: string; name: string; email: string }>;
    aclProfiles: AclProfileItem[];
    permissionCatalog: Array<{ key: string; label: string; group: string }>;
    featureCatalog: Array<{ key: string; label: string; os_backed: boolean; default: boolean; required_module?: string | null }>;
    activeModules?: Record<string, boolean>;
}>();

const isFeatureModuleInactive = (feat: { required_module?: string | null }) => {
    return Boolean(feat.required_module) && !props.activeModules?.[feat.required_module as string];
};

const activeTab = ref<'resellers' | 'acl'>('resellers');

// Configure / Promote Reseller Modal
const showProfileModal = ref(false);
const targetUserId = ref<number | string>('');
const isPromoting = ref(false);

const buildDefaultFeatures = (): Record<string, boolean> => {
    const map: Record<string, boolean> = {};
    for (const f of props.featureCatalog) {
        map[f.key] = f.default;
    }
    return map;
};

const profileForm = useForm({
    acl_profile_id: '' as number | string,
    permission_overrides: {
        grant: [] as string[],
        revoke: [] as string[],
    },
    allowed_features: buildDefaultFeatures(),
    max_users: '' as number | string,
    max_disk_mb: '' as number | string,
    max_bandwidth_mb: '' as number | string,
    allow_overselling: false,
});

const openPromoteModal = () => {
    isPromoting.value = true;
    targetUserId.value = props.eligibleUsers[0]?.id ?? '';
    profileForm.reset();
    profileForm.acl_profile_id = props.aclProfiles[0]?.id ?? '';
    profileForm.allowed_features = buildDefaultFeatures();
    profileForm.allow_overselling = false;
    showProfileModal.value = true;
};

const openEditResellerModal = (reseller: ResellerItem) => {
    isPromoting.value = false;
    targetUserId.value = reseller.id;
    profileForm.acl_profile_id = reseller.profile?.acl_profile_id ?? '';
    profileForm.permission_overrides = {
        grant: [...(reseller.profile?.permission_overrides?.grant ?? [])],
        revoke: [...(reseller.profile?.permission_overrides?.revoke ?? [])],
    };
    profileForm.allowed_features = {
        ...buildDefaultFeatures(),
        ...(reseller.profile?.allowed_features ?? {}),
    };
    profileForm.max_users = reseller.profile?.max_users ?? '';
    profileForm.max_disk_mb = reseller.profile?.max_disk_mb ?? '';
    profileForm.max_bandwidth_mb = reseller.profile?.max_bandwidth_mb ?? '';
    profileForm.allow_overselling = Boolean(reseller.profile?.allow_overselling);
    showProfileModal.value = true;
};

const saveResellerProfile = () => {
    if (!targetUserId.value) return;
    profileForm.put(`/resellers/${targetUserId.value}`, {
        preserveScroll: true,
        onSuccess: () => {
            showProfileModal.value = false;
        },
    });
};

// Reassign Child Users Modal
const showReassignModal = ref(false);
const reassignFrom = ref<ResellerItem | null>(null);
const reassignForm = useForm({
    target_reseller_id: '' as number | string,
});

const openReassignModal = (reseller: ResellerItem) => {
    reassignFrom.value = reseller;
    reassignForm.target_reseller_id = '';
    showReassignModal.value = true;
};

const submitReassign = () => {
    if (!reassignFrom.value) return;
    reassignForm.post(`/resellers/${reassignFrom.value.id}/reassign`, {
        preserveScroll: true,
        onSuccess: () => {
            showReassignModal.value = false;
        },
    });
};

// ACL Profile Modal
const showAclModal = ref(false);
const editingAclProfile = ref<AclProfileItem | null>(null);
const aclForm = useForm({
    name: '',
    description: '',
    permissions: [] as string[],
});

const openCreateAclModal = () => {
    editingAclProfile.value = null;
    aclForm.reset();
    aclForm.permissions = [];
    showAclModal.value = true;
};

const openEditAclModal = (profile: AclProfileItem) => {
    editingAclProfile.value = profile;
    aclForm.name = profile.name;
    aclForm.description = profile.description ?? '';
    aclForm.permissions = [...(profile.permissions ?? [])];
    showAclModal.value = true;
};

const toggleAclPermission = (key: string) => {
    const idx = aclForm.permissions.indexOf(key);
    if (idx === -1) {
        aclForm.permissions.push(key);
    } else {
        aclForm.permissions.splice(idx, 1);
    }
};

const saveAclProfile = () => {
    if (editingAclProfile.value) {
        aclForm.put(`/resellers/acl-profiles/${editingAclProfile.value.id}`, {
            preserveScroll: true,
            onSuccess: () => {
                showAclModal.value = false;
            },
        });
    } else {
        aclForm.post('/resellers/acl-profiles', {
            preserveScroll: true,
            onSuccess: () => {
                showAclModal.value = false;
            },
        });
    }
};

const aclProfileOptions = computed(() =>
    props.aclProfiles.map((p) => ({ value: p.id, label: p.name }))
);

const eligibleUserOptions = computed(() =>
    props.eligibleUsers.map((u) => ({ value: u.id, label: `${u.username} (${u.email})` }))
);

const reassignTargetOptions = computed(() => [
    { value: '', label: 'Root (Administrator / No Reseller)' },
    ...props.resellers
        .filter((r) => r.id !== reassignFrom.value?.id)
        .map((r) => ({ value: r.id, label: `${r.username} (${r.name})` })),
]);

const groupedPermissions = computed(() => {
    const groups: Record<string, Array<{ key: string; label: string; group: string }>> = {};
    for (const perm of props.permissionCatalog) {
        if (!groups[perm.group]) groups[perm.group] = [];
        groups[perm.group].push(perm);
    }
    return groups;
});

const formatLimit = (value: number | null | undefined, suffix = ''): string => {
    if (value === null || value === undefined || value < 0) return 'Unlimited';
    if (value === 0 && suffix !== '') return 'Unlimited';
    return `${value.toLocaleString()}${suffix}`;
};
</script>

<template>
    <Head title="Reseller Management" />

    <div class="space-y-6">
        <UiPageHeader
            title="Reseller Management"
            subtitle="Configure reseller tiers, reusable ACL profiles, resource pools, overselling modes, and child account assignments."
        >
            <template #actions>
                <div class="flex items-center gap-2">
                    <UiButton v-if="activeTab === 'resellers'" variant="primary" @click="openPromoteModal" :disabled="eligibleUsers.length === 0">
                        <Plus class="w-4 h-4 mr-1.5" />
                        Promote User to Reseller
                    </UiButton>
                    <UiButton v-else variant="primary" @click="openCreateAclModal">
                        <Plus class="w-4 h-4 mr-1.5" />
                        New ACL Profile
                    </UiButton>
                </div>
            </template>
        </UiPageHeader>

        <!-- Section Tabs -->
        <div class="flex items-center gap-2 border-b pb-2" style="border-color: var(--theme-border)">
            <button
                type="button"
                class="px-4 py-2 text-sm font-medium rounded-md transition-colors cursor-pointer flex items-center gap-2"
                :style="activeTab === 'resellers'
                    ? 'background: var(--theme-accent); color: var(--theme-accent-contrast, #fff);'
                    : 'color: var(--theme-text-secondary);'"
                @click="activeTab = 'resellers'"
            >
                <Users class="w-4 h-4" />
                Resellers ({{ resellers.length }})
            </button>
            <button
                type="button"
                class="px-4 py-2 text-sm font-medium rounded-md transition-colors cursor-pointer flex items-center gap-2"
                :style="activeTab === 'acl'
                    ? 'background: var(--theme-accent); color: var(--theme-accent-contrast, #fff);'
                    : 'color: var(--theme-text-secondary);'"
                @click="activeTab = 'acl'"
            >
                <Shield class="w-4 h-4" />
                ACL Profiles ({{ aclProfiles.length }})
            </button>
        </div>

        <!-- Resellers Directory -->
        <div v-if="activeTab === 'resellers'" class="space-y-4">
            <UiCard v-if="resellers.length === 0">
                <div class="py-10 text-center text-sm" style="color: var(--theme-text-secondary)">
                    No reseller accounts configured yet. Promote an existing root end-user to get started.
                </div>
            </UiCard>

            <div v-else class="grid grid-cols-1 gap-4">
                <UiCard v-for="reseller in resellers" :key="reseller.id">
                    <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
                        <div class="space-y-1">
                            <div class="flex items-center gap-2 flex-wrap">
                                <span class="font-semibold text-base" style="color: var(--theme-text-primary)">
                                    {{ reseller.username }}
                                </span>
                                <span class="text-sm" style="color: var(--theme-text-secondary)">
                                    ({{ reseller.name }} · {{ reseller.email }})
                                </span>
                                <UiBadge :variant="reseller.status === 'active' ? 'success' : 'warning'">
                                    {{ reseller.status }}
                                </UiBadge>
                                <UiBadge v-if="reseller.profile?.acl_profile_name" variant="info">
                                    {{ reseller.profile.acl_profile_name }}
                                </UiBadge>
                                <UiBadge v-else variant="danger">
                                    No ACL Profile
                                </UiBadge>
                                <UiBadge :variant="reseller.profile?.allow_overselling ? 'warning' : 'neutral'">
                                    {{ reseller.profile?.allow_overselling ? 'Overselling: ON (Actual Usage)' : 'Overselling: OFF (Allocated)' }}
                                </UiBadge>
                            </div>

                            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 pt-2 text-xs" style="color: var(--theme-text-secondary)">
                                <div>
                                    Users: <strong style="color: var(--theme-text-primary)">{{ reseller.usage.users_count }}</strong>
                                    / {{ formatLimit(reseller.profile?.max_users) }}
                                </div>
                                <div>
                                    Disk ({{ reseller.profile?.allow_overselling ? 'Actual' : 'Allocated' }}):
                                    <strong style="color: var(--theme-text-primary)">
                                        {{ reseller.profile?.allow_overselling ? reseller.usage.actual_disk_mb : reseller.usage.allocated_disk_mb }} MB
                                    </strong>
                                    / {{ formatLimit(reseller.profile?.max_disk_mb, ' MB') }}
                                </div>
                                <div>
                                    Bandwidth ({{ reseller.profile?.allow_overselling ? 'Actual' : 'Allocated' }}):
                                    <strong style="color: var(--theme-text-primary)">
                                        {{ reseller.profile?.allow_overselling ? reseller.usage.actual_bandwidth_mb : reseller.usage.allocated_bandwidth_mb }} MB
                                    </strong>
                                    / {{ formatLimit(reseller.profile?.max_bandwidth_mb, ' MB') }}
                                </div>
                            </div>
                        </div>

                        <div class="flex items-center gap-2 shrink-0">
                            <UiButton variant="secondary" size="sm" @click="openEditResellerModal(reseller)">
                                <Sliders class="w-3.5 h-3.5 mr-1.5" />
                                Configure
                            </UiButton>
                            <UiButton
                                variant="secondary"
                                size="sm"
                                :disabled="reseller.child_users_count === 0"
                                @click="openReassignModal(reseller)"
                            >
                                <ArrowRightLeft class="w-3.5 h-3.5 mr-1.5" />
                                Reassign Users ({{ reseller.child_users_count }})
                            </UiButton>
                        </div>
                    </div>
                </UiCard>
            </div>
        </div>

        <!-- ACL Profiles Directory -->
        <div v-else class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <UiCard v-for="profile in aclProfiles" :key="profile.id">
                <div class="flex items-start justify-between gap-3">
                    <div class="space-y-1">
                        <div class="flex items-center gap-2">
                            <h3 class="font-semibold text-base" style="color: var(--theme-text-primary)">
                                {{ profile.name }}
                            </h3>
                            <UiBadge v-if="profile.is_system" variant="neutral">Default Template</UiBadge>
                            <UiBadge variant="info">{{ profile.reseller_profiles_count }} assigned</UiBadge>
                        </div>
                        <p v-if="profile.description" class="text-xs" style="color: var(--theme-text-secondary)">
                            {{ profile.description }}
                        </p>
                    </div>
                    <UiButton variant="secondary" size="sm" @click="openEditAclModal(profile)">
                        <Pencil class="w-3.5 h-3.5 mr-1" />
                        Edit
                    </UiButton>
                </div>

                <div class="mt-3 flex flex-wrap gap-1.5">
                    <UiBadge v-for="perm in profile.permissions" :key="perm" variant="neutral">
                        {{ perm }}
                    </UiBadge>
                </div>
            </UiCard>
        </div>

        <!-- Promote / Configure Reseller Modal -->
        <UiModal :show="showProfileModal" :title="isPromoting ? 'Promote User to Reseller' : 'Configure Reseller Pool & ACL'" max-width="2xl" @close="showProfileModal = false">
            <form class="space-y-4" @submit.prevent="saveResellerProfile">
                <div v-if="isPromoting">
                    <UiSelect
                        v-model="targetUserId"
                        label="Target User"
                        :options="eligibleUserOptions"
                        required
                    />
                </div>

                <UiSelect
                    v-model="profileForm.acl_profile_id"
                    label="ACL Profile Template"
                    :options="aclProfileOptions"
                />

                <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                    <UiInput v-model="profileForm.max_users" type="number" label="Max Child Users (blank = unlimited)" />
                    <UiInput v-model="profileForm.max_disk_mb" type="number" label="Max Disk Pool MB (blank = unlimited)" />
                    <UiInput v-model="profileForm.max_bandwidth_mb" type="number" label="Max Bandwidth Pool MB (blank = unlimited)" />
                </div>

                <div class="pt-1">
                    <UiToggle
                        v-model="profileForm.allow_overselling"
                        label="Allow Overselling (enforce pool caps against actual usage instead of allocated package sums)"
                    />
                </div>

                <div class="space-y-2 pt-2 border-t" style="border-color: var(--theme-border)">
                    <p class="text-xs font-semibold uppercase tracking-wide" style="color: var(--theme-text-secondary)">
                        Allowed Features Ceiling (for Reseller-Created Packages)
                    </p>
                    <div class="grid grid-cols-2 sm:grid-cols-3 gap-2">
                        <label
                            v-for="feat in featureCatalog"
                            :key="feat.key"
                            class="flex items-center gap-2 text-xs cursor-pointer"
                            style="color: var(--theme-text-primary)"
                        >
                            <input
                                v-model="profileForm.allowed_features[feat.key]"
                                type="checkbox"
                                class="rounded shrink-0"
                            />
                            <span class="truncate">{{ feat.label }}</span>
                            <span
                                v-if="isFeatureModuleInactive(feat)"
                                class="shrink-0 px-1.5 py-0.5 rounded text-[10px] font-medium bg-theme-bg-hover text-theme-text-muted border border-theme-border-subtle"
                            >
                                Module inactive
                            </span>
                        </label>
                    </div>
                </div>

                <div class="flex justify-end gap-2 pt-4">
                    <UiButton type="button" variant="secondary" @click="showProfileModal = false">Cancel</UiButton>
                    <UiButton type="submit" variant="primary" :loading="profileForm.processing">Save Configuration</UiButton>
                </div>
            </form>
        </UiModal>

        <!-- Reassign Child Users Modal -->
        <UiModal :show="showReassignModal" title="Reassign Reseller Child Users" @close="showReassignModal = false">
            <form class="space-y-4" @submit.prevent="submitReassign">
                <p class="text-sm" style="color: var(--theme-text-secondary)">
                    Move all {{ reassignFrom?.child_users_count }} child user(s) currently owned by
                    <strong style="color: var(--theme-text-primary)">{{ reassignFrom?.username }}</strong>
                    to root (Admin) or another reseller. Required before deleting or demoting a reseller.
                </p>

                <UiSelect
                    v-model="reassignForm.target_reseller_id"
                    label="Destination Owner"
                    :options="reassignTargetOptions"
                />

                <div class="flex justify-end gap-2 pt-4">
                    <UiButton type="button" variant="secondary" @click="showReassignModal = false">Cancel</UiButton>
                    <UiButton type="submit" variant="primary" :loading="reassignForm.processing">Reassign All Children</UiButton>
                </div>
            </form>
        </UiModal>

        <!-- Create / Edit ACL Profile Modal -->
        <UiModal :show="showAclModal" :title="editingAclProfile ? `Edit ACL Profile: ${editingAclProfile.name}` : 'Create ACL Profile'" max-width="2xl" @close="showAclModal = false">
            <form class="space-y-4" @submit.prevent="saveAclProfile">
                <UiInput v-model="aclForm.name" label="Profile Name" required :error="aclForm.errors.name" />
                <UiInput v-model="aclForm.description" label="Description" :error="aclForm.errors.description" />

                <div class="space-y-3 pt-2 border-t" style="border-color: var(--theme-border)">
                    <div v-for="(perms, groupName) in groupedPermissions" :key="groupName" class="space-y-1.5">
                        <p class="text-xs font-semibold uppercase tracking-wide" style="color: var(--theme-text-secondary)">
                            {{ groupName }}
                        </p>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                            <label
                                v-for="perm in perms"
                                :key="perm.key"
                                class="flex items-center gap-2 text-xs cursor-pointer"
                                style="color: var(--theme-text-primary)"
                            >
                                <input
                                    type="checkbox"
                                    :checked="aclForm.permissions.includes(perm.key)"
                                    class="rounded"
                                    @change="toggleAclPermission(perm.key)"
                                />
                                <span>{{ perm.label }} <span class="opacity-60">({{ perm.key }})</span></span>
                            </label>
                        </div>
                    </div>
                </div>

                <div class="flex justify-end gap-2 pt-4">
                    <UiButton type="button" variant="secondary" @click="showAclModal = false">Cancel</UiButton>
                    <UiButton type="submit" variant="primary" :loading="aclForm.processing">Save ACL Profile</UiButton>
                </div>
            </form>
        </UiModal>
    </div>
</template>
