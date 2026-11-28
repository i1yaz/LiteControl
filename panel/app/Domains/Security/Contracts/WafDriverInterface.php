<?php

declare(strict_types=1);

namespace App\Domains\Security\Contracts;

use App\Exceptions\System\LcCliException;

interface WafDriverInterface
{
    /**
     * Detect web server engine, ModSecurity module, OWASP CRS version, OS family, and capability flags.
     *
     * @return array<string, mixed>
     *
     * @throws LcCliException
     */
    public function detect(): array;

    /**
     * Verify or install the WAF module, managed directories, logrotate, and SELinux contexts.
     *
     * @return array<string, mixed>
     *
     * @throws LcCliException
     */
    public function installOrVerify(?string $osFamily = null): array;

    /**
     * Render and atomically apply global WAF configuration with automatic rollback on failure.
     *
     * @param  array<string, mixed>  $globalPayload
     * @param  list<array<string, mixed>>  $domainPayloads
     * @return array<string, mixed>
     *
     * @throws LcCliException
     */
    public function applyGlobalConfig(array $globalPayload, array $domainPayloads = []): array;

    /**
     * Render and atomically apply per-domain WAF configuration with automatic rollback on failure.
     *
     * @param  array<string, mixed>  $globalPayload
     * @param  array<string, mixed>  $domainPayload
     * @param  list<array<string, mixed>>  $allDomainPayloads
     * @return array<string, mixed>
     *
     * @throws LcCliException
     */
    public function applyDomainConfig(array $globalPayload, array $domainPayload, array $allDomainPayloads = []): array;

    /**
     * Remove per-domain WAF configuration and wiring with automatic rollback on failure.
     *
     * @return array<string, mixed>
     *
     * @throws LcCliException
     */
    public function removeDomainConfig(string $domain): array;

    /**
     * Validate web server and WAF configuration.
     *
     * @return array<string, mixed>
     *
     * @throws LcCliException
     */
    public function validateConfig(): array;

    /**
     * Query redacted, normalized WAF audit hits.
     *
     * @param  array<string, mixed>  $filters
     * @return array{hits: list<array<string, mixed>>, count: int}
     *
     * @throws LcCliException
     */
    public function queryAuditHits(array $filters = []): array;
}
