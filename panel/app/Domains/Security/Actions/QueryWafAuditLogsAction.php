<?php

declare(strict_types=1);

namespace App\Domains\Security\Actions;

use App\Domains\Security\Contracts\WafDriverInterface;
use App\Domains\WebServer\Models\Domain;

final class QueryWafAuditLogsAction
{
    public function __construct(
        private readonly WafDriverInterface $wafDriver,
    ) {}

    /**
     * Query normalized, redacted WAF audit hits. When $scopedDomain is provided,
     * the domain filter is forcefully pinned so tenants can never read another tenant's logs.
     *
     * @param  array<string, mixed>  $filters
     * @return array{hits: list<array<string, mixed>>, count: int}
     */
    public function handle(array $filters = [], ?Domain $scopedDomain = null): array
    {
        if ($scopedDomain !== null) {
            $filters['domain'] = $scopedDomain->domain;
        }

        return $this->wafDriver->queryAuditHits($filters);
    }
}
