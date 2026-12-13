<?php

namespace App\Domains\WebServer\Actions;

use App\Domains\Identity\Models\User;
use App\Domains\Shared\Contracts\AuditLoggerInterface;
use App\Domains\WebServer\Contracts\VhostDriverInterface;
use App\Domains\WebServer\Models\Domain;
use Illuminate\Auth\Access\AuthorizationException;

class UpdateVhostConfAction
{
    public function __construct(
        protected VhostDriverInterface $vhostDriver,
        protected ?AuditLoggerInterface $auditLogger = null
    ) {}

    /**
     * Update Virtual Host configuration.
     */
    public function handle(Domain $domain, string $conf, User $actor, ?string $ipAddress = null): array
    {
        if (! $actor->isAdmin()) {
            throw new AuthorizationException('Only administrators may modify raw VirtualHost configurations.');
        }

        $res = $this->vhostDriver->setConf($domain->domain, $conf);

        ($this->auditLogger ?? app(AuditLoggerInterface::class))->log([
            'user_id' => $actor->id,
            'action' => 'domain.vhost_conf_update',
            'command' => "update vhconf for {$domain->domain}",
            'ip_address' => $ipAddress,
        ]);

        return $res;
    }
}
