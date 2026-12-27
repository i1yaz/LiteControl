<?php

namespace App\Domains\WebServer\Actions;

use App\Domains\HostingPlans\Enums\PanelFeature;
use App\Domains\HostingPlans\Services\FeatureGate;
use App\Domains\HostingPlans\Services\QuotaGate;
use App\Domains\Identity\Models\User;
use App\Domains\Shared\Contracts\AuditLoggerInterface;
use App\Domains\Shared\ValueObjects\TenantContext;
use App\Domains\WebServer\Contracts\SslDriverInterface;
use App\Domains\WebServer\Contracts\VhostDriverInterface;
use App\Domains\WebServer\Models\Domain;
use App\Domains\WebServer\ValueObjects\PublicPath;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;

class CreateSubdomainAction
{
    public ?string $lastWarning = null;

    public function __construct(
        protected VhostDriverInterface $vhostDriver,
        protected ?SslDriverInterface $sslDriver = null,
        protected ?AuditLoggerInterface $auditLogger = null,
        protected ?FeatureGate $featureGate = null,
        protected ?QuotaGate $quotaGate = null,
    ) {}

    /**
     * Create a subdomain virtual host and database record.
     *
     * @throws RuntimeException
     */
    public function handle(Domain $parentDomain, string $prefix, User $actor, array $options = []): Domain
    {
        $this->lastWarning = null;
        $prefix = strtolower(trim($prefix));
        $subdomainFqdn = "{$prefix}.{$parentDomain->domain}";

        $owner = $parentDomain->user;
        $context = new TenantContext(actor: $actor, owner: $owner);

        $featureGate = $this->featureGate ?? app(FeatureGate::class);
        $quotaGate = $this->quotaGate ?? app(QuotaGate::class);

        $featureGate->authorize($context, PanelFeature::Domains);

        $phpVersion = $options['php_version'] ?? $parentDomain->php_version ?? '83';

        try {
            $publicPath = PublicPath::fromNullable(
                isset($options['public_path']) ? (string) $options['public_path'] : null
            );
            $publicSubpath = $publicPath->value();
            $docRoot = $publicPath->resolveDocRoot($owner->username, $subdomainFqdn);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages([
                'public_path' => $e->getMessage(),
            ]);
        }

        // Atomically lock owner quota, persist subdomain record, and provision vhost so
        // OS failure rolls back the DB row and DB failure avoids orphaned OS artifacts.
        $domain = $quotaGate->withOwnerQuotaLock(
            context: $context,
            resourceType: QuotaGate::RESOURCE_SUBDOMAINS,
            callback: function () use ($parentDomain, $owner, $subdomainFqdn, $phpVersion, $docRoot, $publicSubpath, $actor): Domain {
                $domain = new Domain([
                    'parent_domain_id' => $parentDomain->id,
                    'domain' => $subdomainFqdn,
                    'type' => 'subdomain',
                    'php_version' => $phpVersion,
                    'document_root' => $docRoot,
                    'public_path' => $publicSubpath ?: null,
                    'ssl_enabled' => false,
                    'status' => 'active',
                ]);
                $domain->user_id = $parentDomain->user_id;
                $domain->save();

                try {
                    $this->vhostDriver->create(
                        domain: $subdomainFqdn,
                        username: $owner->username,
                        phpVersion: $phpVersion,
                        docRoot: $docRoot
                    );
                } catch (\Throwable $e) {
                    throw new RuntimeException("VirtualHost creation failed: {$e->getMessage()}", previous: $e);
                }

                ($this->auditLogger ?? app(AuditLoggerInterface::class))->log([
                    'user_id' => $actor->id,
                    'action' => 'subdomain.create',
                    'command' => "lc-cli vhost add {$subdomainFqdn} {$owner->username} {$phpVersion} {$docRoot}",
                    'status' => 'success',
                    'details' => [
                        'domain' => $subdomainFqdn,
                        'parent_domain_id' => $parentDomain->id,
                        'user_id' => $owner->id,
                    ],
                ]);

                return $domain;
            },
            errorField: 'subdomain_prefix',
        );

        $requestSsl = filter_var($options['ssl_enabled'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($requestSsl) {
            $sslDriver = $this->sslDriver ?? app(SslDriverInterface::class);
            try {
                $sslDriver->issue($subdomainFqdn, $docRoot, $owner->email ?? '');
                $domain->update([
                    'ssl_enabled' => true,
                    'ssl_expires_at' => now()->addDays(90),
                ]);
            } catch (\Throwable $e) {
                $this->lastWarning = 'SSL certificate could not be issued automatically (DNS records may not have propagated yet). You can issue it later from the SSL page once DNS is pointed.';
                Log::warning("CreateSubdomainAction: SSL auto-issue failed for {$subdomainFqdn}: {$e->getMessage()}");
            }
        }

        return $domain;
    }
}
