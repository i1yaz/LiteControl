<?php

declare(strict_types=1);

namespace App\Domains\Mail\Contracts;

interface DnsResolverInterface
{
    /**
     * Resolve DNS record values for the given hostname and record type (A, AAAA, MX, CNAME, TXT, NS, SRV, CAA).
     *
     * @return list<string>
     */
    public function resolveRecords(string $hostname, string $type): array;
}
