<?php

declare(strict_types=1);

namespace App\Http\Controllers\Identity;

use App\Domains\Identity\Acl\Enums\TeamRole;
use App\Domains\Identity\Actions\CreateAccountMemberAction;
use App\Domains\Identity\Actions\DeleteAccountMemberAction;
use App\Domains\Identity\Actions\UpdateAccountMemberAction;
use App\Domains\Identity\Enums\UserRole;
use App\Domains\Identity\Models\AccountMember;
use App\Domains\Identity\Models\User;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class AccountMemberController extends Controller
{
    public function index(Request $request): Response
    {
        $actor = $request->user();
        $owner = $this->resolveTargetOwner($request, $actor);

        $members = $owner instanceof User
            ? AccountMember::query()
                ->with(['memberUser:id,name,username,email,status', 'invitedBy:id,name,username'])
                ->where('account_owner_id', $owner->id)
                ->latest()
                ->get()
                ->map(static fn (AccountMember $member): array => [
                    'id' => $member->id,
                    'role' => $member->role->value,
                    'role_label' => $member->role->label(),
                    'status' => $member->status,
                    'created_at' => $member->created_at?->toISOString(),
                    'member_user' => $member->memberUser ? [
                        'id' => $member->memberUser->id,
                        'name' => $member->memberUser->name,
                        'username' => $member->memberUser->username,
                        'email' => $member->memberUser->email,
                        'status' => $member->memberUser->status ?? 'active',
                    ] : null,
                ])
                ->values()
                ->all()
            : [];

        return Inertia::render('Identity/Team/Index', [
            'members' => $members,
            'roles' => TeamRole::options(),
            'accountOwner' => $owner instanceof User ? [
                'id' => $owner->id,
                'name' => $owner->name,
                'username' => $owner->username,
            ] : null,
        ]);
    }

    public function store(Request $request, CreateAccountMemberAction $action): RedirectResponse
    {
        $actor = $request->user();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8'],
            'role' => ['required', 'string', Rule::enum(TeamRole::class)],
            'account_owner_id' => ['nullable', 'integer'],
        ]);

        $owner = $this->resolveTargetOwner($request, $actor);
        if (! $owner instanceof User) {
            abort(403, 'Team collaborators can only be added to End-User hosting accounts.');
        }

        Gate::authorize('create', [AccountMember::class, $owner]);

        $member = $action->handle($owner, $validated, $actor, $request->ip());

        return back()->with('success', "Collaborator '{$member->memberUser->name}' added with role {$member->role->label()}.");
    }

    public function update(
        Request $request,
        AccountMember $accountMember,
        UpdateAccountMemberAction $action,
    ): RedirectResponse {
        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'password' => ['nullable', 'string', 'min:8'],
            'role' => ['required', 'string', Rule::enum(TeamRole::class)],
            'status' => ['sometimes', 'string', Rule::in(['active', 'suspended'])],
        ]);

        $updated = $action->handle($accountMember, $validated, $request->user(), $request->ip());

        return back()->with('success', "Collaborator '{$updated->memberUser?->name}' updated.");
    }

    public function suspend(
        Request $request,
        AccountMember $accountMember,
        UpdateAccountMemberAction $action,
    ): RedirectResponse {
        $updated = $action->handle($accountMember, ['status' => 'suspended'], $request->user(), $request->ip());

        return back()->with('success', "Collaborator '{$updated->memberUser?->name}' suspended.");
    }

    public function unsuspend(
        Request $request,
        AccountMember $accountMember,
        UpdateAccountMemberAction $action,
    ): RedirectResponse {
        $updated = $action->handle($accountMember, ['status' => 'active'], $request->user(), $request->ip());

        return back()->with('success', "Collaborator '{$updated->memberUser?->name}' reactivated.");
    }

    public function destroy(
        Request $request,
        AccountMember $accountMember,
        DeleteAccountMemberAction $action,
    ): RedirectResponse {
        $name = $accountMember->memberUser?->name ?? 'Collaborator';
        $action->handle($accountMember, $request->user(), $request->ip());

        return back()->with('success', "Collaborator '{$name}' removed.");
    }

    private function resolveTargetOwner(Request $request, User $actor): ?User
    {
        $requestedOwnerId = $request->input('account_owner_id');

        if ($requestedOwnerId !== null && $requestedOwnerId !== '' && (int) $requestedOwnerId !== (int) $actor->id) {
            $owner = User::query()
                ->visibleTo($actor)
                ->where('role', UserRole::User->value)
                ->whereKey((int) $requestedOwnerId)
                ->first();

            if (! $owner instanceof User) {
                abort(403, 'You are not authorized to manage team members for this account.');
            }

            Gate::authorize('create', [AccountMember::class, $owner]);

            return $owner;
        }

        return $actor->role === UserRole::User ? $actor : null;
    }
}
