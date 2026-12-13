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

class AddFirewallRuleAction
{
    public function __construct(
        protected FirewallDriverInterface $firewallDriver,
        protected ?AuditLoggerInterface $auditLogger = null
    ) {}

    /**
     * Add firewall rule via CLI, insert database record, and write audit log.
     *
     * @param  array  $data  ['name', 'port', 'protocol', 'action', 'source_ip']
     */
    public function handle(array $data, ?User $actor = null, ?string $ipAddress = null): FirewallRule
    {
        $rawPort = $data['port'] ?? null;
        if (! is_int($rawPort) && (! is_string($rawPort) || ! preg_match('/^[0-9]+$/', $rawPort))) {
            throw new InvalidArgumentException('Invalid firewall port. Must be an integer between 1 and 65535.');
        }

        $port = Port::fromInt((int) $rawPort);

        $protocol = (string) ($data['protocol'] ?? 'tcp');
        if (! in_array($protocol, ['tcp', 'udp'], true)) {
            throw new InvalidArgumentException("Invalid firewall protocol '{$protocol}'. Allowed: tcp, udp.");
        }

        $action = (string) ($data['action'] ?? '');
        if (! in_array($action, ['allow', 'deny'], true)) {
            throw new InvalidArgumentException("Invalid firewall action '{$action}'. Allowed: allow, deny.");
        }

        $sourceIp = isset($data['source_ip']) && $data['source_ip'] !== '' ? (string) $data['source_ip'] : null;
        if ($sourceIp !== null && ! StoreUfwRuleRequest::isValidIpOrCidr($sourceIp)) {
            throw new InvalidArgumentException("Invalid source IP/CIDR '{$sourceIp}'.");
        }

        $this->firewallDriver->addRule(
            action: $action,
            port: (string) $port->value,
            protocol: $protocol,
            sourceIp: $sourceIp,
            comment: ! empty($data['name']) ? (string) $data['name'] : null
        );

        return DB::transaction(function () use ($data, $port, $protocol, $action, $sourceIp, $actor, $ipAddress) {
            $rule = FirewallRule::create([
                'name' => $data['name'],
                'port' => (string) $port->value,
                'protocol' => $protocol,
                'action' => $action,
                'source_ip' => $sourceIp ?: 'Anywhere',
            ]);

            $sub = $action === 'allow' ? 'ufw-allow' : 'ufw-deny';

            ($this->auditLogger ?? app(AuditLoggerInterface::class))->log([
                'user_id' => $actor?->id,
                'action' => 'create_firewall_rule',
                'command' => "lc-cli security {$sub} {$port->value}",
                'status' => 'success',
                'ip_address' => $ipAddress,
                'details' => json_encode([
                    'name' => $data['name'],
                    'port' => $port->value,
                    'protocol' => $protocol,
                    'action' => $action,
                    'source_ip' => $sourceIp,
                ]),
            ]);

            return $rule;
        });
    }
}
