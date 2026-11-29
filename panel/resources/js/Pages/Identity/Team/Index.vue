<script setup lang="ts">
import { computed, ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import UiPageHeader from '@shared/Ui/UiPageHeader.vue';
import UiCard from '@shared/Ui/UiCard.vue';
import UiButton from '@shared/Ui/UiButton.vue';
import UiBadge from '@shared/Ui/UiBadge.vue';
import UiModal from '@shared/Ui/UiModal.vue';
import UiInput from '@shared/Ui/UiInput.vue';
import UiPasswordInput from '@shared/Ui/UiPasswordInput.vue';
import UiSelect from '@shared/Ui/UiSelect.vue';
import { confirmDialog } from '@shared/Composables/useDialog';
import { UserPlus, Users, Shield, Pause, Play, Trash2, Pencil } from '@lucide/vue';

interface MemberUser {
    id: number;
    name: string;
    username: string;
    email: string;
    status: string;
}

interface TeamMemberItem {
    id: number;
    role: string;
    role_label: string;
    status: 'active' | 'suspended';
    created_at: string | null;
    member_user: MemberUser | null;
}

interface RoleOption {
    value: string;
    label: string;
    description: string;
}

const props = defineProps<{
    members: TeamMemberItem[];
    roles: RoleOption[];
    accountOwner: { id: number; name: string; username: string } | null;
}>();

const showCreateModal = ref(false);
const showEditModal = ref(false);
const editingMember = ref<TeamMemberItem | null>(null);

const roleSelectOptions = computed(() =>
    props.roles.map((r) => ({ value: r.value, label: r.label })),
);

const createForm = useForm({
    name: '',
    email: '',
    password: '',
    role: props.roles[1]?.value ?? 'web',
    account_owner_id: props.accountOwner?.id ?? null,
});

const editForm = useForm({
    name: '',
    role: 'web',
    password: '',
});

const selectedCreateRoleDescription = computed(
    () => props.roles.find((r) => r.value === createForm.role)?.description ?? '',
);

const selectedEditRoleDescription = computed(
    () => props.roles.find((r) => r.value === editForm.role)?.description ?? '',
);

const openCreateModal = () => {
    createForm.reset();
    createForm.role = props.roles[1]?.value ?? 'web';
    createForm.account_owner_id = props.accountOwner?.id ?? null;
    showCreateModal.value = true;
};

const submitCreate = () => {
    createForm.post('/team', {
        preserveScroll: true,
        onSuccess: () => {
            showCreateModal.value = false;
            createForm.reset();
        },
    });
};

const openEditModal = (member: TeamMemberItem) => {
    editingMember.value = member;
    editForm.name = member.member_user?.name ?? '';
    editForm.role = member.role;
    editForm.password = '';
    showEditModal.value = true;
};

const submitEdit = () => {
    if (!editingMember.value) return;

    editForm.put(`/team/${editingMember.value.id}`, {
        preserveScroll: true,
        onSuccess: () => {
            showEditModal.value = false;
            editingMember.value = null;
        },
    });
};

const toggleStatus = (member: TeamMemberItem) => {
    const endpoint = member.status === 'active'
        ? `/team/${member.id}/suspend`
        : `/team/${member.id}/unsuspend`;

    router.post(endpoint, {}, { preserveScroll: true });
};

const removeMember = async (member: TeamMemberItem) => {
    const label = member.member_user?.name || member.member_user?.email || 'this collaborator';
    const ok = await confirmDialog({
        title: 'Remove Collaborator',
        message: `Remove ${label} from your team? Their panel login will be revoked immediately.`,
        confirmText: 'Remove',
        variant: 'danger',
    });

    if (!ok) return;

    router.delete(`/team/${member.id}`, { preserveScroll: true });
};
</script>

<template>
    <Head title="Team Collaborators" />

    <div class="space-y-6">
        <UiPageHeader
            title="Team Collaborators"
            subtitle="Grant scoped panel access to collaborators without sharing your primary hosting credentials."
        >
            <template #actions>
                <UiButton variant="primary" :disabled="!accountOwner" @click="openCreateModal">
                    <UserPlus class="w-4 h-4" />
                    <span>Add Collaborator</span>
                </UiButton>
            </template>
        </UiPageHeader>

        <!-- Role Capabilities Summary -->
        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4">
            <UiCard v-for="role in roles" :key="role.value" class="p-4">
                <div class="flex items-center gap-2 mb-1.5">
                    <Shield class="w-4 h-4 text-theme-accent" />
                    <h3 class="text-sm font-semibold text-theme-text-primary">{{ role.label }}</h3>
                </div>
                <p class="text-xs text-theme-text-secondary leading-relaxed">
                    {{ role.description }}
                </p>
            </UiCard>
        </div>

        <!-- Collaborators Table -->
        <UiCard>
            <div class="p-4 border-b border-theme-border flex items-center justify-between">
                <div class="flex items-center gap-2">
                    <Users class="w-4 h-4 text-theme-accent" />
                    <h2 class="text-sm font-semibold text-theme-text-primary">
                        Account Collaborators ({{ members.length }})
                    </h2>
                </div>
                <span v-if="accountOwner" class="text-xs text-theme-text-secondary">
                    Account: <strong class="text-theme-text-primary">{{ accountOwner.username }}</strong>
                </span>
            </div>

            <div v-if="members.length === 0" class="p-10 text-center">
                <Users class="w-10 h-10 mx-auto mb-3 text-theme-text-muted opacity-60" />
                <p class="text-sm font-medium text-theme-text-primary">No team collaborators yet</p>
                <p class="text-xs text-theme-text-secondary mt-1 mb-4">
                    Add a collaborator with a Web, Database, Email, or Administrator role.
                </p>
                <UiButton v-if="accountOwner" variant="primary" @click="openCreateModal">
                    <UserPlus class="w-4 h-4" />
                    <span>Add Collaborator</span>
                </UiButton>
            </div>

            <div v-else class="overflow-x-auto">
                <table class="w-full text-left border-collapse text-sm">
                    <thead>
                        <tr class="border-b border-theme-border text-xs uppercase tracking-wider text-theme-text-secondary">
                            <th class="px-4 py-3 font-medium">Collaborator</th>
                            <th class="px-4 py-3 font-medium">Role</th>
                            <th class="px-4 py-3 font-medium">Status</th>
                            <th class="px-4 py-3 font-medium text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-theme-border">
                        <tr v-for="member in members" :key="member.id" class="hover:bg-theme-bg-surface/40">
                            <td class="px-4 py-3">
                                <div class="font-medium text-theme-text-primary">
                                    {{ member.member_user?.name ?? 'Unknown' }}
                                </div>
                                <div class="text-xs text-theme-text-secondary">
                                    {{ member.member_user?.email }}
                                </div>
                            </td>
                            <td class="px-4 py-3">
                                <UiBadge variant="info">{{ member.role_label }}</UiBadge>
                            </td>
                            <td class="px-4 py-3">
                                <UiBadge :variant="member.status === 'active' ? 'success' : 'warning'">
                                    {{ member.status === 'active' ? 'Active' : 'Suspended' }}
                                </UiBadge>
                            </td>
                            <td class="px-4 py-3 text-right">
                                <div class="inline-flex items-center gap-1.5">
                                    <UiButton size="sm" variant="secondary" @click="openEditModal(member)">
                                        <Pencil class="w-3.5 h-3.5" />
                                        <span>Edit</span>
                                    </UiButton>
                                    <UiButton size="sm" variant="secondary" @click="toggleStatus(member)">
                                        <Pause v-if="member.status === 'active'" class="w-3.5 h-3.5" />
                                        <Play v-else class="w-3.5 h-3.5" />
                                        <span>{{ member.status === 'active' ? 'Suspend' : 'Unsuspend' }}</span>
                                    </UiButton>
                                    <UiButton size="sm" variant="danger" @click="removeMember(member)">
                                        <Trash2 class="w-3.5 h-3.5" />
                                    </UiButton>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </UiCard>

        <!-- Add Collaborator Modal -->
        <UiModal :show="showCreateModal" title="Add Team Collaborator" @close="showCreateModal = false">
            <form class="space-y-4" @submit.prevent="submitCreate">
                <UiInput
                    v-model="createForm.name"
                    label="Full Name"
                    placeholder="Alex Developer"
                    :error="createForm.errors.name"
                    required
                />
                <UiInput
                    v-model="createForm.email"
                    type="email"
                    label="Email Address"
                    placeholder="alex@example.com"
                    :error="createForm.errors.email"
                    required
                />
                <UiPasswordInput
                    v-model="createForm.password"
                    label="Password"
                    placeholder="Minimum 8 characters"
                    :error="createForm.errors.password"
                    required
                />
                <div>
                    <UiSelect
                        v-model="createForm.role"
                        label="Collaborator Role"
                        :options="roleSelectOptions"
                        :error="createForm.errors.role"
                    />
                    <p v-if="selectedCreateRoleDescription" class="mt-1.5 text-xs text-theme-text-secondary">
                        {{ selectedCreateRoleDescription }}
                    </p>
                </div>

                <div class="flex justify-end gap-2 pt-2">
                    <UiButton type="button" variant="secondary" @click="showCreateModal = false">
                        Cancel
                    </UiButton>
                    <UiButton type="submit" variant="primary" :disabled="createForm.processing">
                        Add Collaborator
                    </UiButton>
                </div>
            </form>
        </UiModal>

        <!-- Edit Collaborator Modal -->
        <UiModal :show="showEditModal" title="Edit Collaborator" @close="showEditModal = false">
            <form class="space-y-4" @submit.prevent="submitEdit">
                <UiInput
                    v-model="editForm.name"
                    label="Full Name"
                    :error="editForm.errors.name"
                    required
                />
                <div>
                    <UiSelect
                        v-model="editForm.role"
                        label="Collaborator Role"
                        :options="roleSelectOptions"
                        :error="editForm.errors.role"
                    />
                    <p v-if="selectedEditRoleDescription" class="mt-1.5 text-xs text-theme-text-secondary">
                        {{ selectedEditRoleDescription }}
                    </p>
                </div>
                <UiPasswordInput
                    v-model="editForm.password"
                    label="New Password (optional)"
                    placeholder="Leave blank to keep current password"
                    :error="editForm.errors.password"
                />

                <div class="flex justify-end gap-2 pt-2">
                    <UiButton type="button" variant="secondary" @click="showEditModal = false">
                        Cancel
                    </UiButton>
                    <UiButton type="submit" variant="primary" :disabled="editForm.processing">
                        Save Changes
                    </UiButton>
                </div>
            </form>
        </UiModal>
    </div>
</template>
