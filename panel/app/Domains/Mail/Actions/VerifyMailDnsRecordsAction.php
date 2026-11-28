<?php

declare(strict_types=1);

namespace App\Domains\Mail\Actions;

use App\Domains\Identity\Models\User;
use App\Domains\Mail\Contracts\DnsResolverInterface;
use App\Domains\Mail\Models\MailDomain;
use App\Domains\Mail\Queries\RequiredMailDnsRecordsQuery;

final class VerifyMailDnsRecordsAction
{
    public function __construct(
        private readonly DnsResolverInterface $dnsResolver,
        private readonly RequiredMailDnsRecordsQuery $dnsRecordsQuery,
        private readonly VerifyDkimDnsAction $verifyDkimDnsAction,
    ) {}

    /**
     * Check live DNS for all required mail DNS records of a domain.
     *
     * @return array{
     *     records: list<array{
     *         key: string,
     *         purpose: string,
     *         type: string,
     *         host: string,
     *         status: 'verified'|'missing'|'mismatch',
     *         found: list<string>
     *     }>,
     *     verified_count: int,
     *     total_count: int
     * }
     */
    public function execute(
        User $actor,
        MailDomain $mailDomain,
        ?string $serverIpv4 = null,
        ?string $serverIpv6 = null,
    ): array {
        $activeKey = $mailDomain->dkimKeys()
            ->where('status', 'active')
            ->latest('id')
            ->first();

        $requiredRecords = $this->dnsRecordsQuery->execute(
            mailDomain: $mailDomain,
            serverIpv4: $serverIpv4,
            serverIpv6: $serverIpv6,
            activeDkimKey: $activeKey,
        );

        $results = [];
        $verifiedCount = 0;

        foreach ($requiredRecords as $record) {
            $purpose = (string) $record['purpose'];
            $type = strtoupper((string) $record['type']);
            $host = (string) $record['name'];
            $expected = (string) $record['value'];
            $key = "{$purpose}|{$type}|{$host}";

            if ($purpose === 'DKIM' && $activeKey !== null) {
                $dkimResult = $this->verifyDkimDnsAction->execute($actor, $activeKey);
                $found = $this->dnsResolver->resolveRecords($host, 'TXT');
                $status = $dkimResult['verified']
                    ? 'verified'
                    : ($found === [] ? 'missing' : 'mismatch');
            } else {
                $found = $this->dnsResolver->resolveRecords($host, $type);
                $status = $this->evaluateStatus($purpose, $type, $expected, $found, $mailDomain->mailHost());
            }

            if ($status === 'verified') {
                $verifiedCount++;
            }

            $results[] = [
                'key' => $key,
                'purpose' => $purpose,
                'type' => $type,
                'host' => $host,
                'status' => $status,
                'found' => $found,
            ];
        }

        return [
            'records' => $results,
            'verified_count' => $verifiedCount,
            'total_count' => count($results),
        ];
    }

    /**
     * @param  list<string>  $found
     * @return 'verified'|'missing'|'mismatch'
     */
    private function evaluateStatus(
        string $purpose,
        string $type,
        string $expected,
        array $found,
        string $mailHost,
    ): string {
        if ($found === []) {
            return 'missing';
        }

        return match ($type) {
            'A', 'AAAA' => $this->matchesIp($expected, $found) ? 'verified' : 'mismatch',
            'MX', 'CNAME' => $this->matchesHostname($expected, $found) ? 'verified' : 'mismatch',
            'TXT' => $this->matchesTxt($purpose, $expected, $found, $mailHost) ? 'verified' : 'mismatch',
            default => in_array($expected, $found, true) ? 'verified' : 'mismatch',
        };
    }

    /**
     * @param  list<string>  $found
     */
    private function matchesIp(string $expected, array $found): bool
    {
        if ($expected === '<SERVER_IPV4>') {
            return $found !== [];
        }

        $expectedNormalized = strtolower(trim($expected));
        foreach ($found as $ip) {
            if (strtolower(trim($ip)) === $expectedNormalized) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $found
     */
    private function matchesHostname(string $expected, array $found): bool
    {
        $expectedHost = rtrim(strtolower(trim($expected)), '.');
        foreach ($found as $target) {
            if (rtrim(strtolower(trim($target)), '.') === $expectedHost) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $found
     */
    private function matchesTxt(string $purpose, string $expected, array $found, string $mailHost): bool
    {
        $normalizedExpected = $this->normalizeSpaces($expected);
        $mailHostLower = strtolower(trim($mailHost));

        foreach ($found as $candidate) {
            $normalized = $this->normalizeSpaces($candidate);

            if ($normalized === $normalizedExpected) {
                return true;
            }

            if ($purpose === 'SPF' && stripos($normalized, 'v=spf1') === 0) {
                $lower = strtolower($normalized);
                if (str_contains($lower, "a:{$mailHostLower}") || preg_match('/\bmx\b/', $lower) === 1) {
                    return true;
                }
            }

            if ($purpose === 'DMARC' && stripos($normalized, 'v=dmarc1') === 0) {
                return true;
            }

            if ($purpose === 'MTA-STS' && stripos($normalized, 'v=stsv1') === 0) {
                return true;
            }

            if ($purpose === 'TLS-RPT' && stripos($normalized, 'v=tlsrptv1') === 0) {
                return true;
            }
        }

        return false;
    }

    private function normalizeSpaces(string $value): string
    {
        return trim((string) preg_replace('/\s+/', ' ', str_replace('"', '', $value)));
    }
}
