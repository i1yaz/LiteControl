<?php

declare(strict_types=1);

namespace App\Domains\Identity\Actions;

use App\Domains\Identity\Models\AccountMember;
use App\Domains\Identity\Models\User;
use App\Domains\Shared\Contracts\AuditLoggerInterface;
use Illuminate\Support\Facades\DB;

class DeleteAccountMemberAction
{
    public function __construct(
        protected ?AuditLoggerInterface $auditLogger = null,
    ) {}

    /**
     * Remove a team collaborator and delete its panel-only TeamMember User row in a transaction
     * so the email can be re-invited cleanly. Never calls UserDriverInterface.
     */
    public function handle(
        AccountMember $member,
        User $actor,
        ?string $ipAddress = null,
    ): void {
        if ($actor->isTeamMember()) {
            abort(403, 'Team collaborators cannot manage other team members.');
        }

        $member->loadMissing('memberUser');
        $memberUser = $member->memberUser;
        $ownerId = $member->account_owner_id;
        $memberUserId = $member->member_user_id;
        $memberEmail = $memberUser?->email;

        DB::transaction(function () use ($member, $memberUser): void {
            $member->delete();

            if ($memberUser instanceof User && $memberUser->isTeamMember()) {
                $memberUser->delete();
            }
        });

        ($this->auditLogger ?? app(AuditLoggerInterface::class))->log([
            'user_id' => $actor->id,
            'action' => 'team.member.delete',
            'command' => 'team member remove '.($memberEmail ?? "#{$memberUserId}"),
            'status' => 'success',
            'ip_address' => $ipAddress,
            'details' => [
                'account_owner_id' => $ownerId,
                'member_user_id' => $memberUserId,
                'email' => $memberEmail,
            ],
        ]);
    }
}
