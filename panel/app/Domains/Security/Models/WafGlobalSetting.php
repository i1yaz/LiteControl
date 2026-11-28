<?php

declare(strict_types=1);

namespace App\Domains\Security\Models;

use App\Domains\Security\ValueObjects\WafMode;
use Illuminate\Database\Eloquent\Model;

class WafGlobalSetting extends Model
{
    protected $fillable = [
        'mode',
        'paranoia_level',
        'detection_paranoia_level',
        'anomaly_inbound_threshold',
        'anomaly_outbound_threshold',
        'request_body_limit',
        'request_body_no_files_limit',
        'response_inspection_enabled',
        'global_disabled_rule_ids',
        'sync_status',
        'last_error',
        'applied_at',
    ];

    protected function casts(): array
    {
        return [
            'mode' => WafMode::class,
            'paranoia_level' => 'integer',
            'detection_paranoia_level' => 'integer',
            'anomaly_inbound_threshold' => 'integer',
            'anomaly_outbound_threshold' => 'integer',
            'request_body_limit' => 'integer',
            'request_body_no_files_limit' => 'integer',
            'response_inspection_enabled' => 'boolean',
            'global_disabled_rule_ids' => 'array',
            'applied_at' => 'datetime',
        ];
    }

    public static function current(): self
    {
        return self::query()->firstOrCreate(
            ['id' => 1],
            [
                'mode' => WafMode::DetectionOnly->value,
                'paranoia_level' => 1,
                'detection_paranoia_level' => 0,
                'anomaly_inbound_threshold' => 5,
                'anomaly_outbound_threshold' => 4,
                'request_body_limit' => 13107200,
                'request_body_no_files_limit' => 1048576,
                'response_inspection_enabled' => false,
                'global_disabled_rule_ids' => [],
                'sync_status' => 'synced',
            ]
        );
    }

    /**
     * Serialize to the locked engine-agnostic CLI JSON contract.
     *
     * @return array<string, mixed>
     */
    public function toCliPayload(): array
    {
        $ids = array_values(array_unique(array_map('intval', $this->global_disabled_rule_ids ?? [])));
        sort($ids);

        return [
            'mode' => ($this->mode instanceof WafMode ? $this->mode : WafMode::from((string) $this->mode))->value,
            'paranoia_level' => (int) $this->paranoia_level,
            'detection_paranoia_level' => (int) $this->detection_paranoia_level,
            'anomaly_inbound_threshold' => (int) $this->anomaly_inbound_threshold,
            'anomaly_outbound_threshold' => (int) $this->anomaly_outbound_threshold,
            'request_body_limit' => (int) $this->request_body_limit,
            'request_body_no_files_limit' => (int) $this->request_body_no_files_limit,
            'response_inspection_enabled' => (bool) $this->response_inspection_enabled,
            'global_disabled_rule_ids' => $ids,
        ];
    }
}
