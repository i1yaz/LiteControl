<?php

declare(strict_types=1);

namespace App\Domains\Mail\Infrastructure;

use App\Domains\Mail\Contracts\DnsResolverInterface;

class PhpDnsResolver implements DnsResolverInterface
{
    /**
     * @return list<string>
     */
    public function resolveRecords(string $hostname, string $type): array
    {
        $normalizedType = strtoupper(trim($type));
        $dnsType = match ($normalizedType) {
            'A' => DNS_A,
            'AAAA' => DNS_AAAA,
            'MX' => DNS_MX,
            'CNAME' => DNS_CNAME,
            'TXT' => DNS_TXT,
            'NS' => DNS_NS,
            'SRV' => DNS_SRV,
            'CAA' => DNS_CAA,
            default => null,
        };

        if ($dnsType === null) {
            return [];
        }

        $records = @dns_get_record($hostname, $dnsType);
        if (! is_array($records)) {
            return [];
        }

        $values = [];
        foreach ($records as $record) {
            $value = $this->extractRecordValue($record, $normalizedType);
            if ($value !== null && $value !== '') {
                $values[] = $value;
            }
        }

        return $values;
    }

    /**
     * @param  array<string, mixed>  $record
     */
    private function extractRecordValue(array $record, string $type): ?string
    {
        return match ($type) {
            'A' => isset($record['ip']) && is_string($record['ip']) ? $record['ip'] : null,
            'AAAA' => isset($record['ipv6']) && is_string($record['ipv6']) ? $record['ipv6'] : null,
            'MX', 'CNAME', 'NS' => isset($record['target']) && is_string($record['target']) ? $record['target'] : null,
            'TXT' => $this->extractTxtValue($record),
            'SRV' => isset($record['target']) && is_string($record['target'])
                ? sprintf('%d %d %d %s', (int) ($record['pri'] ?? 0), (int) ($record['weight'] ?? 0), (int) ($record['port'] ?? 0), $record['target'])
                : null,
            'CAA' => isset($record['tag'], $record['value'])
                ? sprintf('%d %s "%s"', (int) ($record['flags'] ?? 0), (string) $record['tag'], (string) $record['value'])
                : null,
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $record
     */
    private function extractTxtValue(array $record): ?string
    {
        if (isset($record['entries']) && is_array($record['entries']) && $record['entries'] !== []) {
            return implode('', array_map(static fn (mixed $entry): string => (string) $entry, $record['entries']));
        }

        if (isset($record['txt']) && is_string($record['txt'])) {
            return $record['txt'];
        }

        return null;
    }
}
