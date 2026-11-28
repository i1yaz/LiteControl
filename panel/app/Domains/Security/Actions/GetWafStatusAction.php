<?php

declare(strict_types=1);

namespace App\Domains\Security\Actions;

use App\Domains\Security\Contracts\WafDriverInterface;
use App\Domains\Security\Models\WafGlobalSetting;

final class GetWafStatusAction
{
    public function __construct(
        private readonly WafDriverInterface $wafDriver,
    ) {}

    /**
     * Retrieve detected engine capabilities and current persisted global WAF settings.
     *
     * @return array{engine: array<string, mixed>, settings: WafGlobalSetting}
     */
    public function handle(): array
    {
        $engine = $this->wafDriver->detect();
        $settings = WafGlobalSetting::current();

        return [
            'engine' => $engine,
            'settings' => $settings,
        ];
    }
}
