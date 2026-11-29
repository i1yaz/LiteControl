<?php

declare(strict_types=1);

namespace App\Domains\Identity\Actions;

use App\Domains\Identity\Acl\Enums\TeamRole;
use App\Domains\Identity\Models\AccountMember;
use App\Domains\Identity\Models\User;
use App\Domains\Shared\Contracts\AuditLoggerInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class UpdateAccountMemberAction
{
    public function __construct(
        protected ?AuditLoggerInterface $auditLogger = null,
    ) {}

    /**
     * Update a team member's role, status, or display name/password.
     *
     * @param  array{role?: string|TeamRole, status?: string, name?: string, password?: ?string}  $data
     */
    public function handle(
        AccountMember $member,
        array $data,
        User $actor,
        ?string $ipAddress = null,
    ): AccountMember {
        if ($actor->isTeamMember()) {
            abort(403, 'Team collaborators cannot manage other team members.');
        }

        $member->loadMissing('memberUser');

        $role = array_key_exists('role', $data) && $data['role'] !== null
            ? ($data['role'] instanceof TeamRole ? $data['role'] : TeamRole::from((string) $data['role']))
            : $member->role;

        $status = array_key_exists('status', $data) && $data['status'] !== null
            ? (string) $data['status']
            : $member->status;

        if (! in_array($status, ['active', 'suspended'], true)) {
            throw new InvalidArgumentException("Invalid team member status '{$status}'.");
        }

        DB::transaction(function () use ($member, $role, $status, $data): void {
            $member->role = $role;
            $member->status = $status;
            $member->save();

            $memberUser = $member->memberUser;
            if ($memberUser instanceof User) {
                $dirty = false;

                if (isset($data['name']) && trim((string) $data['name']) !== '') {
                    $memberUser->name = trim((string) $data['name']);
                    $dirty = true;
                }

                if (! empty($data['password'])) {
                    $memberUser->password = $data['password'];
                    $dirty = true;
                }

                if ($dirty) {
                    $memberUser->save();
                }
            }
        });

        ($this->auditLogger ?? app(AuditLoggerInterface::class))->log([
            'user_id' => $actor->id,
            'action' => 'team.member.update',
            'command' => "team member update #{$member->id} role:{$member->role->value} status:{$member->status}",
            'status' => 'success',
            'ip_address' => $ipAddress,
            'details' => [
                'account_owner_id' => $member->account_owner_id,
                'member_user_id' => $member->member_user_id,
                'role' => $member->role->value,
                'status' => $member->status,
            ],
        ]);

        return $member->fresh(['memberUser', 'accountOwner']);
    }
}
