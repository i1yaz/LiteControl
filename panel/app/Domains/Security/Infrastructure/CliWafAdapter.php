<?php

declare(strict_types=1);

namespace App\Domains\Security\Infrastructure;

use App\Domains\Security\Contracts\WafDriverInterface;
use App\Exceptions\System\LcCliException;
use App\Support\Cli\LcCliService;

final class CliWafAdapter implements WafDriverInterface
{
    public function __construct(
        private readonly LcCliService $lcCli,
    ) {}

    public function detect(): array
    {
        return $this->runWaf(['detect'], 'Failed to detect WAF engine and capabilities.');
    }

    public function installOrVerify(?string $osFamily = null): array
    {
        $args = ['install-verify'];
        if ($osFamily !== null && $osFamily !== '') {
            $args[] = '--os-family';
            $args[] = $osFamily;
        }

        return $this->runWaf($args, 'Failed to install or verify WAF module.');
    }

    public function applyGlobalConfig(array $globalPayload, array $domainPayloads = []): array
    {
        $payload = [
            'global' => $globalPayload,
            'domains' => array_values($domainPayloads),
        ];

        $encoded = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        return $this->runWaf(
            ['apply-global', '--payload', $encoded],
            'Failed to apply global WAF configuration.',
            ['apply-global', '--payload', '[REDACTED]']
        );
    }

    public function applyDomainConfig(array $globalPayload, array $domainPayload, array $allDomainPayloads = []): array
    {
        $payload = [
            'global' => $globalPayload,
            'domain' => $domainPayload,
            'domains' => array_values($allDomainPayloads),
        ];

        $encoded = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        return $this->runWaf(
            ['apply-domain', '--payload', $encoded],
            'Failed to apply domain WAF configuration.',
            ['apply-domain', '--payload', '[REDACTED]']
        );
    }

    public function removeDomainConfig(string $domain): array
    {
        return $this->runWaf(
            ['remove-domain', '--domain', $domain],
            "Failed to remove WAF configuration for {$domain}."
        );
    }

    public function validateConfig(): array
    {
        return $this->runWaf(['validate'], 'WAF configuration validation failed.');
    }

    public function queryAuditHits(array $filters = []): array
    {
        $args = ['logs'];

        $flagMap = [
            'domain' => '--domain',
            'client_ip' => '--client-ip',
            'rule_id' => '--rule-id',
            'action' => '--action',
            'since' => '--since',
            'until' => '--until',
            'limit' => '--limit',
            'offset' => '--offset',
        ];

        foreach ($flagMap as $key => $flag) {
            if (isset($filters[$key]) && $filters[$key] !== '' && $filters[$key] !== null) {
                $args[] = $flag;
                $args[] = (string) $filters[$key];
            }
        }

        $data = $this->runWaf($args, 'Failed to query WAF audit logs.');
        $hits = is_array($data['hits'] ?? null) ? array_values($data['hits']) : [];

        return [
            'hits' => $hits,
            'count' => (int) ($data['count'] ?? count($hits)),
        ];
    }

    /**
     * @param  list<string>  $args
     * @param  list<string>|null  $safeLogArgs
     * @return array<string, mixed>
     *
     * @throws LcCliException
     */
    private function runWaf(array $args, string $defaultError, ?array $safeLogArgs = null): array
    {
        $res = $this->lcCli->run('waf', $args);

        if (($res['status'] ?? '') !== 'success') {
            throw new LcCliException(
                (string) ($res['message'] ?? $defaultError),
                'waf',
                $safeLogArgs ?? $args,
                $res
            );
        }

        return is_array($res['data'] ?? null) ? $res['data'] : [];
    }
}
