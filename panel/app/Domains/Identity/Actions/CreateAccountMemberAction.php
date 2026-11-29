<?php

declare(strict_types=1);

namespace App\Domains\Identity\Actions;

use App\Domains\Identity\Acl\Enums\TeamRole;
use App\Domains\Identity\Enums\UserRole;
use App\Domains\Identity\Models\AccountMember;
use App\Domains\Identity\Models\User;
use App\Domains\Shared\Contracts\AuditLoggerInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class CreateAccountMemberAction
{
    public function __construct(
        protected ?AuditLoggerInterface $auditLogger = null,
    ) {}

    /**
     * Create a panel-only TeamMember login bound 1-to-1 to a UserRole::User account owner.
     * Never creates a Linux OS user or home directory.
     *
     * @param  array{name: string, email: string, password: string, role: string|TeamRole}  $data
     */
    public function handle(
        User $accountOwner,
        array $data,
        User $actor,
        ?string $ipAddress = null,
    ): AccountMember {
        if ($accountOwner->role !== UserRole::User) {
            throw new InvalidArgumentException('Team collaborators can only be added to End-User hosting accounts.');
        }

        if ($actor->isTeamMember()) {
            abort(403, 'Team collaborators cannot manage other team members.');
        }

        $email = strtolower(trim((string) $data['email']));
        if (User::query()->where('email', $email)->exists()) {
            throw ValidationException::withMessages([
                'email' => 'A user with this email address already exists.',
            ]);
        }

        $teamRole = $data['role'] instanceof TeamRole
            ? $data['role']
            : TeamRole::from((string) $data['role']);

        $username = $this->generateUniqueUsername($email);

        $member = DB::transaction(function () use ($accountOwner, $data, $email, $username, $teamRole, $actor): AccountMember {
            $memberUser = new User([
                'name' => trim((string) $data['name']),
                'username' => $username,
                'email' => $email,
                'password' => $data['password'],
                'status' => 'active',
            ]);
            // Assign role, reseller_id, and package_id explicitly outside mass assignment.
            $memberUser->role = UserRole::TeamMember;
            $memberUser->reseller_id = null;
            $memberUser->package_id = null;
            $memberUser->save();

            $membership = new AccountMember([
                'role' => $teamRole,
                'status' => 'active',
            ]);
            $membership->account_owner_id = $accountOwner->id;
            $membership->member_user_id = $memberUser->id;
            $membership->invited_by_user_id = $actor->id;
            $membership->save();

            return $membership;
        });

        ($this->auditLogger ?? app(AuditLoggerInterface::class))->log([
            'user_id' => $actor->id,
            'action' => 'team.member.create',
            'command' => "team member add {$email} role:{$teamRole->value}",
            'status' => 'success',
            'ip_address' => $ipAddress,
            'details' => [
                'account_owner_id' => $accountOwner->id,
                'member_user_id' => $member->member_user_id,
                'email' => $email,
                'role' => $teamRole->value,
            ],
        ]);

        return $member->load(['memberUser', 'accountOwner']);
    }

    private function generateUniqueUsername(string $email): string
    {
        $local = Str::before($email, '@');
        $prefix = preg_replace('/[^a-z0-9]/', '', strtolower($local)) ?: 'member';
        $prefix = substr($prefix, 0, 8);

        do {
            $candidate = 'tm_'.$prefix.'_'.strtolower(Str::random(4));
        } while (User::query()->where('username', $candidate)->exists());

        return $candidate;
    }
}
