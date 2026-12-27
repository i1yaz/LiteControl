<?php

declare(strict_types=1);

namespace App\Domains\Mail\Actions;

use App\Domains\Identity\Models\User;
use App\Domains\Mail\Contracts\DnsResolverInterface;
use App\Domains\Mail\Infrastructure\CliMailServerAdapter;
use App\Domains\Mail\Jobs\ReconcileMailServerJob;
use App\Domains\Mail\Models\MailDomain;
use App\Domains\Mail\Models\MailPendingPurge;
use App\Domains\Mail\ValueObjects\DnsTxtVerificationToken;
use App\Domains\Shared\Contracts\AuditLoggerInterface;
use App\Domains\Shared\Contracts\DomainOwnershipCheckerInterface;
use App\Domains\Shared\Events\MailDnsRecordsChanged;
use App\Domains\Shared\ValueObjects\DomainName;
use App\Domains\WebServer\Models\Domain as WebDomain;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class EnableMailDomainAction
{
    private const RESERVED_DOMAINS = [
        'localhost',
        'localdomain',
        'example.com',
        'example.org',
        'example.net',
        'gmail.com',
        'googlemail.com',
        'outlook.com',
        'hotmail.com',
        'live.com',
        'msn.com',
        'yahoo.com',
        'icloud.com',
        'me.com',
        'mac.com',
        'aol.com',
        'proton.me',
        'protonmail.com',
        'zoho.com',
        'yandex.com',
        'mail.com',
        'gmx.com',
        'fastmail.com',
    ];

    private const RESERVED_TLDS = [
        'localhost',
        'localdomain',
        'local',
        'internal',
        'invalid',
        'test',
        'example',
    ];

    public function __construct(
        private readonly DomainOwnershipCheckerInterface $ownershipChecker,
        private readonly AuditLoggerInterface $auditLogger,
        private readonly DnsResolverInterface $dnsResolver,
    ) {}

    public function execute(
        User $actor,
        User $owner,
        DomainName $domain,
        bool $adminOverride = false,
        int $defaultQuotaMb = 1024,
        int $maxAccounts = 50,
        bool $verifyDnsTxt = false,
        int $outboundHourlyLimit = 200,
        ?string $mailSubdomain = 'mail',
        bool $useSharedMailHost = false,
        ?string $serverMailHostname = null,
    ): MailDomain {
        if ($this->isDeniedDomain($domain->value)) {
            throw ValidationException::withMessages([
                'domain' => "Domain '{$domain->value}' is reserved or on the public-suffix denylist and cannot be enabled for mail.",
            ]);
        }

        [$resolvedMailHost, $resolvedUsesSharedHost] = $this->resolveMailHostname(
            actor: $actor,
            domain: $domain,
            mailSubdomain: $mailSubdomain,
            useSharedMailHost: $useSharedMailHost,
            serverMailHostname: $serverMailHostname,
        );

        $canBypass = $adminOverride && $actor->isAdmin();
        $ownershipSource = null;

        if ($canBypass) {
            $ownershipSource = 'admin_override';
        } elseif ($this->ownershipChecker->userOwnsDomain($owner->id, $domain)) {
            $ownershipSource = 'webserver';
        } elseif ($verifyDnsTxt) {
            $expectedToken = DnsTxtVerificationToken::forUserAndDomain(
                $owner->id,
                $domain->value,
                (string) config('app.key'),
            );
            $recordName = DnsTxtVerificationToken::recordName($domain->value);
            $txtRecords = $this->dnsResolver->resolveRecords($recordName, 'TXT');

            $verified = false;
            foreach ($txtRecords as $candidate) {
                if ($expectedToken->matches($candidate)) {
                    $verified = true;
                    break;
                }
            }

            if (! $verified) {
                throw ValidationException::withMessages([
                    'domain' => "DNS TXT ownership verification failed for '{$domain->value}'. Publish TXT record '{$recordName}' with value '{$expectedToken->value}' and retry.",
                ]);
            }

            $ownershipSource = 'dns_txt';
        } else {
            throw ValidationException::withMessages([
                'domain' => "Domain '{$domain->value}' is not owned by the target user.",
            ]);
        }

        if ($outboundHourlyLimit < 1 || $outboundHourlyLimit > MailDomain::ADMIN_MAX_OUTBOUND_HOURLY_LIMIT) {
            throw ValidationException::withMessages([
                'outbound_hourly_limit' => 'Outbound hourly limit must be between 1 and '.MailDomain::ADMIN_MAX_OUTBOUND_HOURLY_LIMIT.'.',
            ]);
        }

        if (! $actor->isAdmin() && $outboundHourlyLimit > MailDomain::TENANT_MAX_OUTBOUND_HOURLY_LIMIT) {
            throw ValidationException::withMessages([
                'outbound_hourly_limit' => 'Outbound hourly limit cannot exceed '.MailDomain::TENANT_MAX_OUTBOUND_HOURLY_LIMIT.' messages per hour for non-administrator accounts.',
            ]);
        }

        if (MailPendingPurge::where('domain', $domain->value)->exists()) {
            throw ValidationException::withMessages([
                'domain' => "Domain '{$domain->value}' has a pending purge tombstone and cannot be re-enabled until cleanup completes.",
            ]);
        }

        $mailDomain = DB::transaction(function () use ($actor, $owner, $domain, $resolvedMailHost, $resolvedUsesSharedHost, $ownershipSource, $defaultQuotaMb, $maxAccounts, $outboundHourlyLimit): MailDomain {
            if (MailDomain::where('domain', $domain->value)->lockForUpdate()->exists()) {
                throw ValidationException::withMessages([
                    'domain' => "Mail is already enabled for domain '{$domain->value}'.",
                ]);
            }

            if (! $resolvedUsesSharedHost) {
                $this->assertStandaloneMailHostAvailable($owner, $domain->value, $resolvedMailHost);
            }

            $record = new MailDomain([
                'domain' => $domain->value,
                'mail_hostname' => $resolvedMailHost,
                'uses_shared_mail_host' => $resolvedUsesSharedHost,
                'ownership_source' => $ownershipSource,
                'active' => true,
                'default_quota_mb' => $defaultQuotaMb,
                'max_accounts' => $maxAccounts,
                'outbound_hourly_limit' => $outboundHourlyLimit,
            ]);
            $record->user_id = $owner->id;
            $record->save();

            $this->auditLogger->log([
                'user_id' => $actor->id,
                'action' => 'mail.domain.enabled',
                'target_type' => MailDomain::class,
                'target_id' => $record->id,
                'metadata' => [
                    'domain' => $domain->value,
                    'mail_hostname' => $resolvedMailHost,
                    'uses_shared_mail_host' => $resolvedUsesSharedHost,
                    'owner_id' => $owner->id,
                    'ownership_source' => $ownershipSource,
                ],
            ]);

            return $record;
        });

        ReconcileMailServerJob::dispatch('all');
        MailDnsRecordsChanged::dispatch($domain->value, []);

        return $mailDomain;
    }

    /**
     * Resolve and validate the effective mail hostname for this domain.
     *
     * @return array{0: string, 1: bool}
     */
    private function resolveMailHostname(
        User $actor,
        DomainName $domain,
        ?string $mailSubdomain,
        bool $useSharedMailHost,
        ?string $serverMailHostname,
    ): array {
        if ($useSharedMailHost) {
            if (! $actor->isAdmin()) {
                throw ValidationException::withMessages([
                    'use_shared_mail_host' => "Only administrators can use the server's shared mail hostname.",
                ]);
            }

            $sharedHost = strtolower(trim((string) ($serverMailHostname ?? CliMailServerAdapter::resolveServerMailHostname() ?? '')));
            if ($sharedHost === '') {
                throw ValidationException::withMessages([
                    'use_shared_mail_host' => 'No server mail hostname is configured. Install Mail Core with a server hostname first.',
                ]);
            }

            try {
                $validatedShared = new DomainName($sharedHost);
            } catch (InvalidArgumentException) {
                throw ValidationException::withMessages([
                    'use_shared_mail_host' => "Configured server mail hostname '{$sharedHost}' is not a valid FQDN.",
                ]);
            }

            return [$validatedShared->value, true];
        }

        if ($mailSubdomain === null) {
            return ["mail.{$domain->value}", false];
        }

        $cleanSub = strtolower(trim($mailSubdomain, " \t\n\r\0\x0B."));
        if ($cleanSub === '') {
            return [$domain->value, false];
        }

        // Validate each DNS label in the subdomain prefix (e.g. "mail", "email", "mx", "eu.mail").
        foreach (explode('.', $cleanSub) as $label) {
            if ($label === '' || strlen($label) > 63 || ! preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $label)) {
                throw ValidationException::withMessages([
                    'mail_subdomain' => "Invalid mail subdomain '{$mailSubdomain}'. Use lowercase letters, numbers, and hyphens only (e.g. mail, email, mx).",
                ]);
            }
        }

        $candidateHost = "{$cleanSub}.{$domain->value}";
        try {
            $validated = new DomainName($candidateHost);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages([
                'mail_subdomain' => $e->getMessage(),
            ]);
        }

        return [$validated->value, false];
    }

    /**
     * Ensure a standalone mail_hostname is globally unique across MailDomains and does not
     * collide with a subdomain or domain namespace owned by another tenant.
     */
    private function assertStandaloneMailHostAvailable(User $owner, string $domainValue, string $resolvedMailHost): void
    {
        if (MailDomain::query()->referencingMailHost($resolvedMailHost)->lockForUpdate()->exists()) {
            throw ValidationException::withMessages([
                'mail_subdomain' => "Mail hostname '{$resolvedMailHost}' is already in use by another mail domain.",
            ]);
        }

        $namespaceCandidates = $this->moreSpecificSuffixes($resolvedMailHost, $domainValue);
        if ($namespaceCandidates === []) {
            return;
        }

        $webCollision = WebDomain::query()
            ->whereIn('domain', $namespaceCandidates)
            ->where('user_id', '!=', $owner->id)
            ->exists();

        if ($webCollision) {
            throw ValidationException::withMessages([
                'mail_subdomain' => "Mail hostname '{$resolvedMailHost}' collides with a domain owned by another account.",
            ]);
        }

        $mailCollision = MailDomain::query()
            ->whereIn('domain', $namespaceCandidates)
            ->where('user_id', '!=', $owner->id)
            ->exists();

        if ($mailCollision) {
            throw ValidationException::withMessages([
                'mail_subdomain' => "Mail hostname '{$resolvedMailHost}' collides with a mail domain owned by another account.",
            ]);
        }
    }

    /**
     * Return all hostnames from $mailHost up to (but excluding) $baseDomain, or [$mailHost] if equal.
     * Example: ('mail.sub.example.com', 'example.com') => ['mail.sub.example.com', 'sub.example.com'].
     *
     * @return list<string>
     */
    private function moreSpecificSuffixes(string $mailHost, string $baseDomain): array
    {
        $candidates = [];
        $current = strtolower($mailHost);
        $base = strtolower($baseDomain);

        if ($current === $base) {
            return [$current];
        }

        while ($current !== '' && $current !== $base && str_contains($current, '.')) {
            $candidates[] = $current;
            $dotPos = strpos($current, '.');
            if ($dotPos === false) {
                break;
            }
            $current = substr($current, $dotPos + 1);
        }

        return $candidates;
    }

    private function isDeniedDomain(string $domain): bool
    {
        foreach (self::RESERVED_DOMAINS as $denied) {
            if ($domain === $denied || str_ends_with($domain, '.'.$denied)) {
                return true;
            }
        }

        $parts = explode('.', $domain);
        $tld = end($parts);

        return in_array($tld, self::RESERVED_TLDS, true);
    }
}
