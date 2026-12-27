<?php

declare(strict_types=1);

namespace App\Domains\Dns\Services;

use App\Domains\Dns\ValueObjects\ZoneNameNormalizer;
use App\Domains\HostingPlans\Enums\PanelFeature;
use App\Domains\HostingPlans\Services\FeatureGate;
use App\Domains\Identity\Acl\AclGate;
use App\Domains\Identity\Acl\Enums\ResellerPermission;
use App\Domains\Identity\Acl\Enums\TeamPermission;
use App\Domains\Identity\Acl\TeamAclGate;
use App\Domains\Identity\Models\User;
use App\Domains\Shared\ValueObjects\TenantContext;
use App\Domains\WebServer\Models\Domain;

final class DnsZoneAuthorizer
{
    public function __construct(
        private readonly ZoneNameNormalizer $normalizer,
        private readonly FeatureGate $featureGate,
        private readonly AclGate $aclGate,
        private readonly TeamAclGate $teamAclGate,
    ) {}

    /**
     * Normalize a PowerDNS zone name (stripping trailing dot and lowercasing) for Domain matching.
     */
    public function normalizeZoneToDomain(string $zoneName): string
    {
        return rtrim(strtolower(trim($zoneName)), '.');
    }

    /**
     * Determine whether a zone name represents a reverse DNS zone (.in-addr.arpa / .ip6.arpa).
     */
    public function isReverseZone(string $zoneName): bool
    {
        return $this->normalizer->reverseType($zoneName) !== null;
    }

    /**
     * Filter a PowerDNS zone list to zones visible to the actor.
     * Admins see all forward and reverse zones; non-admins see only forward zones
     * matching Domain::visibleTo($actor).
     *
     * @param  list<array<string, mixed>>  $zones
     * @return list<array<string, mixed>>
     */
    public function filterVisibleZones(User $actor, array $zones): array
    {
        if ($actor->isAdmin()) {
            return $zones;
        }

        $allowedDomains = $this->visibleDomainLookup($actor);
        if ($allowedDomains === []) {
            return [];
        }

        return array_values(array_filter(
            $zones,
            function (array $zone) use ($allowedDomains): bool {
                if (! empty($zone['is_reverse'])) {
                    return false;
                }

                $rawName = (string) ($zone['ascii_name'] ?? $zone['name'] ?? '');
                if ($rawName === '' || $this->isReverseZone($rawName)) {
                    return false;
                }

                return isset($allowedDomains[$this->normalizeZoneToDomain($rawName)]);
            },
        ));
    }

    /**
     * Filter cross-zone PowerDNS search results to zones visible to the actor.
     *
     * @param  list<array<string, mixed>>  $results
     * @return list<array<string, mixed>>
     */
    public function filterSearchResults(User $actor, array $results): array
    {
        if ($actor->isAdmin()) {
            return $results;
        }

        $allowedDomains = $this->visibleDomainLookup($actor);
        if ($allowedDomains === []) {
            return [];
        }

        return array_values(array_filter(
            $results,
            function (array $entry) use ($allowedDomains): bool {
                $zoneName = (string) ($entry['zone_id'] ?? $entry['zone'] ?? $entry['name'] ?? '');
                if ($zoneName === '' || $this->isReverseZone($zoneName)) {
                    return false;
                }

                return isset($allowedDomains[$this->normalizeZoneToDomain($zoneName)]);
            },
        ));
    }

    /**
     * Resolve the Domain model matching a forward PowerDNS zone within the actor's tenant scope.
     */
    public function resolveMatchedDomain(User $actor, string $zoneName): ?Domain
    {
        if ($this->isReverseZone($zoneName)) {
            return null;
        }

        $normalized = $this->normalizeZoneToDomain($zoneName);
        if ($normalized === '') {
            return null;
        }

        return Domain::query()
            ->with('user.package')
            ->visibleTo($actor)
            ->whereRaw('LOWER(domain) = ?', [$normalized])
            ->first();
    }

    /**
     * Non-throwing check for viewing a DNS zone (records, export).
     */
    public function canViewZone(User $actor, string $zoneName): bool
    {
        if ($actor->isAdmin()) {
            return true;
        }

        if (! $this->teamAclGate->allows($actor, TeamPermission::DomainsManage)) {
            return false;
        }

        $domain = $this->resolveMatchedDomain($actor, $zoneName);
        if (! $domain instanceof Domain || ! $domain->user instanceof User) {
            return false;
        }

        if ($actor->isReseller() && ! $domain->isOwnedBy($actor)) {
            if (! $this->aclGate->allows($actor, ResellerPermission::DnsManage)) {
                return false;
            }
        }

        return $this->featureGate->allows($domain->user, PanelFeature::Dns);
    }

    /**
     * Authorize viewing a DNS zone, aborting with 403 on failure.
     */
    public function authorizeViewZone(User $actor, string $zoneName): ?Domain
    {
        if ($actor->isAdmin()) {
            return null;
        }

        if (! $this->teamAclGate->allows($actor, TeamPermission::DomainsManage)) {
            abort(403, 'You do not have permission to view DNS zones.');
        }

        $domain = $this->resolveMatchedDomain($actor, $zoneName);
        if (! $domain instanceof Domain || ! $domain->user instanceof User) {
            abort(403, 'You do not have access to this DNS zone.');
        }

        if ($actor->isReseller() && ! $domain->isOwnedBy($actor)) {
            $this->aclGate->authorize($actor, ResellerPermission::DnsManage);
        }

        $context = TenantContext::forOwnedResource($actor, $domain);
        $this->featureGate->authorize($context, PanelFeature::Dns, allowAdminOverride: false);

        return $domain;
    }

    /**
     * Non-throwing check for mutating a DNS zone's records or SOA.
     */
    public function canMutateZone(User $actor, string $zoneName): bool
    {
        if ($actor->isAdmin()) {
            return true;
        }

        if (! $this->teamAclGate->allows($actor, TeamPermission::DomainsManage)) {
            return false;
        }

        $domain = $this->resolveMatchedDomain($actor, $zoneName);
        if (! $domain instanceof Domain || ! $domain->user instanceof User) {
            return false;
        }

        if ($actor->isReseller() && ! $domain->isOwnedBy($actor)) {
            if (! $this->aclGate->allows($actor, ResellerPermission::DnsManage)) {
                return false;
            }
        }

        return $this->featureGate->allows($domain->user, PanelFeature::Dns);
    }

    /**
     * Authorize mutating a DNS zone's records or SOA, aborting with 403 on failure.
     */
    public function authorizeMutateZone(
        User $actor,
        string $zoneName,
        bool $recordAudit = true,
        ?string $ipAddress = null,
    ): ?Domain {
        if ($actor->isAdmin()) {
            return null;
        }

        if (! $this->teamAclGate->allows($actor, TeamPermission::DomainsManage)) {
            abort(403, 'You do not have permission to manage DNS zones.');
        }

        $domain = $this->resolveMatchedDomain($actor, $zoneName);
        if (! $domain instanceof Domain || ! $domain->user instanceof User) {
            abort(403, 'You do not have access to this DNS zone.');
        }

        if ($actor->isReseller() && ! $domain->isOwnedBy($actor)) {
            $this->aclGate->authorize($actor, ResellerPermission::DnsManage);
        }

        $context = TenantContext::forOwnedResource($actor, $domain);
        $this->featureGate->authorize(
            context: $context,
            feature: PanelFeature::Dns,
            allowAdminOverride: false,
            recordAudit: $recordAudit,
            ipAddress: $ipAddress,
        );

        return $domain;
    }

    /**
     * @return array<string, true>
     */
    private function visibleDomainLookup(User $actor): array
    {
        $domains = Domain::query()
            ->with('user.package')
            ->visibleTo($actor)
            ->get(['id', 'user_id', 'domain']);

        $canManageChildDns = ! $actor->isReseller()
            || $this->aclGate->allows($actor, ResellerPermission::DnsManage);

        $lookup = [];
        foreach ($domains as $domain) {
            if (! $domain->user instanceof User) {
                continue;
            }

            if ($actor->isReseller() && ! $domain->isOwnedBy($actor) && ! $canManageChildDns) {
                continue;
            }

            if (! $this->featureGate->allows($domain->user, PanelFeature::Dns)) {
                continue;
            }

            $normalized = $this->normalizeZoneToDomain((string) $domain->domain);
            if ($normalized !== '') {
                $lookup[$normalized] = true;
            }
        }

        return $lookup;
    }
}
