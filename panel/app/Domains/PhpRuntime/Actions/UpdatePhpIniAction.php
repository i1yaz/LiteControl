<?php

declare(strict_types=1);

namespace App\Domains\PhpRuntime\Actions;

use App\Domains\Identity\Models\User;
use App\Domains\PhpRuntime\Contracts\PhpRuntimeDriverInterface;
use App\Domains\PhpRuntime\ValueObjects\PhpIniDirective;
use App\Domains\PhpRuntime\ValueObjects\PhpVersion;
use App\Domains\Shared\Contracts\AuditLoggerInterface;
use InvalidArgumentException;

class UpdatePhpIniAction
{
    public function __construct(
        protected PhpRuntimeDriverInterface $phpRuntime,
        protected ?AuditLoggerInterface $auditLogger = null
    ) {}

    public function handle(PhpVersion $version, array $directives, User $actor, ?string $ipAddress = null): array
    {
        $validatedDirectives = [];

        foreach ($directives as $key => $val) {
            $keyStr = (string) $key;
            $keyError = PhpIniDirective::validationErrorForKey($keyStr);
            if ($keyError !== null) {
                throw new InvalidArgumentException($keyError);
            }

            if ($val !== null) {
                $validatedDirectives[] = new PhpIniDirective($keyStr, (string) $val);
            }
        }

        $updated = [];

        foreach ($validatedDirectives as $directive) {
            $this->phpRuntime->setIni($version, $directive->key, $directive->value);
            $updated[] = $directive->key;
        }

        ($this->auditLogger ?? app(AuditLoggerInterface::class))->log([
            'user_id' => $actor->id,
            'action' => 'php.ini_update',
            'command' => "lc-cli php ini-set {$version->value}",
            'status' => 'success',
            'ip_address' => $ipAddress,
            'details' => ['version' => $version->value, 'updated' => $updated],
        ]);

        return $updated;
    }
}
