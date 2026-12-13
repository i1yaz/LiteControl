<?php

namespace App\Domains\PanelConfig\Queries;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

class ThemeManager
{
    private const MAX_MANIFEST_BYTES = 16384;

    private const ID_PATTERN = '/^[a-z0-9_-]{1,50}$/';

    /**
     * Expected optional/display string fields and their maximum lengths.
     *
     * @var array<string, int>
     */
    private const STRING_FIELD_LIMITS = [
        'name' => 100,
        'description' => 500,
        'version' => 50,
        'author' => 100,
        'layout_type' => 50,
        'color_scheme' => 30,
        'progress_color' => 30,
    ];

    protected string $fallback = 'avionics';

    /**
     * Return all discovered theme manifests indexed by theme ID.
     *
     * @return array<string, array<string, mixed>>
     */
    public function available(): array
    {
        $themes = [];
        $pattern = resource_path('js/Themes/*/theme.json');

        foreach (File::glob($pattern) as $path) {
            $size = File::size($path);
            if ($size === false || $size > self::MAX_MANIFEST_BYTES) {
                Log::warning('Skipping invalid theme manifest.', [
                    'path' => $path,
                    'reason' => 'manifest_size_exceeded',
                    'size' => $size,
                ]);

                continue;
            }

            $manifest = json_decode(File::get($path), true);
            if (! is_array($manifest) || array_is_list($manifest)) {
                Log::warning('Skipping invalid theme manifest.', [
                    'path' => $path,
                    'reason' => 'invalid_json_object',
                ]);

                continue;
            }

            $id = $manifest['id'] ?? null;
            $dirName = basename(dirname($path));
            if (! is_string($id) || ! preg_match(self::ID_PATTERN, $id) || $id !== $dirName) {
                Log::warning('Skipping invalid theme manifest.', [
                    'path' => $path,
                    'reason' => 'invalid_or_mismatched_id',
                ]);

                continue;
            }

            if (! $this->hasValidDisplayFields($manifest)) {
                Log::warning('Skipping invalid theme manifest.', [
                    'path' => $path,
                    'reason' => 'invalid_display_fields',
                ]);

                continue;
            }

            $themes[$id] = $manifest;
        }

        return $themes;
    }

    /**
     * Validate expected display fields before sharing manifests with Inertia.
     *
     * @param  array<string, mixed>  $manifest
     */
    private function hasValidDisplayFields(array $manifest): bool
    {
        if (! isset($manifest['name']) || ! is_string($manifest['name']) || trim($manifest['name']) === '') {
            return false;
        }

        foreach (self::STRING_FIELD_LIMITS as $field => $maxLength) {
            if (! array_key_exists($field, $manifest)) {
                continue;
            }

            if (! is_string($manifest[$field]) || mb_strlen($manifest[$field]) > $maxLength) {
                return false;
            }
        }

        if (array_key_exists('fonts', $manifest)) {
            if (! is_array($manifest['fonts']) || count($manifest['fonts']) > 10) {
                return false;
            }

            foreach ($manifest['fonts'] as $font) {
                if (! is_string($font) || mb_strlen($font) > 512) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Resolve the active theme manifest for the current request.
     *
     * @return array<string, mixed>
     */
    public function resolve(?Request $request = null): array
    {
        $available = $this->available();
        $fallbackId = config('themes.fallback', $this->fallback);

        $candidate = $request?->user()?->theme
            ?? $request?->session()?->get('theme')
            ?? config('themes.default', $fallbackId);

        if (isset($available[$candidate])) {
            return $available[$candidate];
        }

        if (isset($available[$fallbackId])) {
            return $available[$fallbackId];
        }

        return reset($available) ?: [
            'id' => 'avionics',
            'name' => 'Avionics Telemetry',
            'description' => 'Tactical avionics interface with monospace instrumentation.',
            'layout_type' => 'vertical-sidebar',
            'color_scheme' => 'dark',
            'progress_color' => '#ff6b35',
            'fonts' => [],
        ];
    }
}
