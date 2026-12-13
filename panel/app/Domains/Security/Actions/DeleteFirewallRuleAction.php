<?php

namespace App\Domains\Security\Actions;

use App\Domains\Identity\Models\User;
use App\Domains\Security\Contracts\FirewallDriverInterface;
use App\Domains\Security\Models\FirewallRule;
use App\Domains\Shared\Contracts\AuditLoggerInterface;
use App\Domains\Shared\ValueObjects\Port;
use App\Http\Requests\Security\StoreUfwRuleRequest;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class DeleteFirewallRuleAction
{
    public function __construct(
        protected FirewallDriverInterface $firewallDriver,
        protected ?AuditLoggerInterface $auditLogger = null
    ) {}

    /**
     * Delete a managed firewall rule via CLI, delete DB record, and write audit log.
     */
    public function handle(FirewallRule|int $rule, ?User $actor = null, ?string $ipAddress = null): void
    {
        $dbRule = $rule instanceof FirewallRule ? $rule : FirewallRule::findOrFail($rule);

        $rawPort = (string) $dbRule->port;
        if (! preg_match('/^[0-9]+$/', $rawPort)) {
            throw new InvalidArgumentException("Managed firewall rule #{$dbRule->id} has an invalid port.");
        }

        $port = Port::fromInt((int) $rawPort);

        $proto = ($dbRule->protocol && $dbRule->protocol !== 'any') ? (string) $dbRule->protocol : 'tcp';
        if (! in_array($proto, ['tcp', 'udp'], true)) {
            throw new InvalidArgumentException("Managed firewall rule #{$dbRule->id} has an invalid protocol.");
        }

        $targetSpec = "{$port->value}/{$proto}";
        $sourceIp = trim((string) ($dbRule->source_ip ?? ''));
        if ($sourceIp !== '' && strcasecmp($sourceIp, 'Anywhere') !== 0) {
            if (! StoreUfwRuleRequest::isValidIpOrCidr($sourceIp)) {
                throw new InvalidArgumentException("Managed firewall rule #{$dbRule->id} has an invalid source IP.");
            }
            $targetSpec .= "@{$sourceIp}";
        }

        $this->firewallDriver->deleteRule($targetSpec);

        DB::transaction(function () use ($dbRule, $targetSpec, $actor, $ipAddress) {
            $ruleId = $dbRule->id;
            $dbRule->delete();

            ($this->auditLogger ?? app(AuditLoggerInterface::class))->log([
                'user_id' => $actor?->id,
                'action' => 'delete_firewall_rule',
                'command' => "lc-cli security ufw-delete {$targetSpec}",
                'status' => 'success',
                'ip_address' => $ipAddress,
                'details' => json_encode(['rule_id' => $ruleId, 'spec' => $targetSpec]),
            ]);
        });
    }
}
