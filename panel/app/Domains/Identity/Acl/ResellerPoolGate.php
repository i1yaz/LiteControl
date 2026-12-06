<?php

declare(strict_types=1);

namespace App\Domains\Identity\Acl;

use App\Domains\HostingPlans\Enums\PanelFeature;
use App\Domains\HostingPlans\Models\Package;
use App\Domains\Identity\Acl\Models\ResellerProfile;
use App\Domains\Identity\Contracts\UserDriverInterface;
use App\Domains\Identity\Models\User;
use Illuminate\Validation\ValidationException;

class ResellerPoolGate
{
    public function __construct(
        protected ?UserDriverInterface $userDriver = null,
    ) {}

    /**
     * Assert a reseller has sufficient pool capacity to create a new child user
     * or reassign an existing child user to a new package.
     *
     * @param  array{disk_mb?: int|float, bandwidth_mb?: int|float}|null  $actualUsageOverride
     *
     * @throws ValidationException
     */
    public function assertCanAssignUser(
        User $reseller,
        Package $package,
        ?User $existingChild = null,
        ?array $actualUsageOverride = null,
    ): void {
        if ($reseller->isAdmin()) {
            return;
        }

        $profile = $this->requireProfile($reseller, 'package_id');

        // 0. Enforce reseller allowed_features ceiling on the assigned package
        $this->assertPackageFeaturesAllowed($reseller, $package->resolvedFeatures());

        // 1. Check max_users cap on new child creation
        if ($existingChild === null && $profile->max_users !== null && $profile->max_users >= 0) {
            $currentChildren = $reseller->childUsers()->count();
            if ($currentChildren >= $profile->max_users) {
                throw ValidationException::withMessages([
                    'username' => "Reseller user pool limit reached ({$profile->max_users} max users).",
                ]);
            }
        }

        // 2. Check disk & bandwidth pool limits
        if ($profile->allow_overselling) {
            $this->assertOversellingPoolCapacity($reseller, $profile, $actualUsageOverride);
        } else {
            $this->assertAllocatedPoolCapacity(
                reseller: $reseller,
                profile: $profile,
                incomingDiskMb: (int) $package->disk_quota_mb,
                incomingBandwidthMb: (int) $package->bandwidth_mb,
                excludeChildId: $existingChild?->id,
            );
        }
    }

    /**
     * Re-validate reseller pool capacity when a reseller updates quotas on a package
     * that is already assigned to child users under allow_overselling = false.
     *
     * @throws ValidationException
     */
    public function assertPackageQuotaUpdateAllowed(
        User $reseller,
        Package $package,
        int $newDiskQuotaMb,
        int $newBandwidthMb,
    ): void {
        if ($reseller->isAdmin()) {
            return;
        }

        $profile = $this->requireProfile($reseller, 'disk_quota_mb');

        if ($profile->allow_overselling) {
            return;
        }

        $children = $reseller->childUsers()->with('package')->get();
        if ($children->isEmpty()) {
            return;
        }

        $affectedCount = $children->where('package_id', $package->id)->count();
        if ($affectedCount === 0) {
            return;
        }

        $hasFiniteDiskCap = $profile->max_disk_mb !== null && $profile->max_disk_mb > 0;
        $hasFiniteBandwidthCap = $profile->max_bandwidth_mb !== null && $profile->max_bandwidth_mb > 0;

        if ($hasFiniteDiskCap && $newDiskQuotaMb === 0) {
            throw ValidationException::withMessages([
                'disk_quota_mb' => 'Cannot set unlimited disk quota on an in-use package when reseller pool disk is capped and overselling is disabled.',
            ]);
        }

        if ($hasFiniteBandwidthCap && $newBandwidthMb === 0) {
            throw ValidationException::withMessages([
                'bandwidth_mb' => 'Cannot set unlimited bandwidth quota on an in-use package when reseller pool bandwidth is capped and overselling is disabled.',
            ]);
        }

        $totalDisk = 0;
        $totalBandwidth = 0;

        foreach ($children as $child) {
            if ((int) $child->package_id === (int) $package->id) {
                $totalDisk += $newDiskQuotaMb;
                $totalBandwidth += $newBandwidthMb;
            } elseif ($child->package instanceof Package) {
                $totalDisk += (int) $child->package->disk_quota_mb;
                $totalBandwidth += (int) $child->package->bandwidth_mb;
            }
        }

        if ($hasFiniteDiskCap && $totalDisk > $profile->max_disk_mb) {
            throw ValidationException::withMessages([
                'disk_quota_mb' => "Reseller disk pool exceeded: total allocated disk ({$totalDisk} MB) exceeds pool limit ({$profile->max_disk_mb} MB).",
            ]);
        }

        if ($hasFiniteBandwidthCap && $totalBandwidth > $profile->max_bandwidth_mb) {
            throw ValidationException::withMessages([
                'bandwidth_mb' => "Reseller bandwidth pool exceeded: total allocated bandwidth ({$totalBandwidth} MB) exceeds pool limit ({$profile->max_bandwidth_mb} MB).",
            ]);
        }
    }

    /**
     * Enforce the reseller_profiles.allowed_features ceiling on reseller-created/updated packages.
     *
     * @param  array<string, mixed>  $features
     *
     * @throws ValidationException
     */
    public function assertPackageFeaturesAllowed(User $reseller, array $features): void
    {
        if ($reseller->isAdmin()) {
            return;
        }

        $profile = $this->requireProfile($reseller, 'features');
        $disallowed = [];

        foreach (PanelFeature::cases() as $feature) {
            $requested = filter_var($features[$feature->value] ?? false, FILTER_VALIDATE_BOOLEAN);
            if ($requested && ! $profile->isFeatureAllowed($feature)) {
                $disallowed[] = $feature->label();
            }
        }

        if ($disallowed !== []) {
            throw ValidationException::withMessages([
                'features' => 'The following features exceed your reseller allowed_features ceiling: '.implode(', ', $disallowed).'.',
            ]);
        }
    }

    /**
     * Compute current pool usage summary (both allocated and actual) for UI display and diagnostics.
     *
     * @param  array{disk_mb?: int|float, bandwidth_mb?: int|float}|null  $actualUsageOverride
     * @return array{users_count: int, allocated_disk_mb: int, allocated_bandwidth_mb: int, actual_disk_mb: int, actual_bandwidth_mb: int}
     */
    public function summarizeUsage(User $reseller, ?array $actualUsageOverride = null): array
    {
        $children = $reseller->childUsers()->with('package')->get();

        $allocatedDisk = 0;
        $allocatedBandwidth = 0;

        foreach ($children as $child) {
            if ($child->package instanceof Package) {
                $allocatedDisk += (int) $child->package->disk_quota_mb;
                $allocatedBandwidth += (int) $child->package->bandwidth_mb;
            }
        }

        $actual = $this->resolveActualUsage($children->pluck('username')->all(), $actualUsageOverride);

        return [
            'users_count' => $children->count(),
            'allocated_disk_mb' => $allocatedDisk,
            'allocated_bandwidth_mb' => $allocatedBandwidth,
            'actual_disk_mb' => $actual['disk_mb'],
            'actual_bandwidth_mb' => $actual['bandwidth_mb'],
        ];
    }

    /**
     * @throws ValidationException
     */
    private function assertAllocatedPoolCapacity(
        User $reseller,
        ResellerProfile $profile,
        int $incomingDiskMb,
        int $incomingBandwidthMb,
        ?int $excludeChildId = null,
    ): void {
        $hasFiniteDiskCap = $profile->max_disk_mb !== null && $profile->max_disk_mb > 0;
        $hasFiniteBandwidthCap = $profile->max_bandwidth_mb !== null && $profile->max_bandwidth_mb > 0;

        if ($hasFiniteDiskCap && $incomingDiskMb === 0) {
            throw ValidationException::withMessages([
                'package_id' => 'Cannot assign an unlimited-disk package when overselling is disabled and your reseller disk pool is capped.',
            ]);
        }

        if ($hasFiniteBandwidthCap && $incomingBandwidthMb === 0) {
            throw ValidationException::withMessages([
                'package_id' => 'Cannot assign an unlimited-bandwidth package when overselling is disabled and your reseller bandwidth pool is capped.',
            ]);
        }

        $childrenQuery = $reseller->childUsers()->with('package');
        if ($excludeChildId !== null) {
            $childrenQuery->whereKeyNot($excludeChildId);
        }

        $allocatedDisk = $incomingDiskMb;
        $allocatedBandwidth = $incomingBandwidthMb;

        foreach ($childrenQuery->get() as $child) {
            if ($child->package instanceof Package) {
                $allocatedDisk += (int) $child->package->disk_quota_mb;
                $allocatedBandwidth += (int) $child->package->bandwidth_mb;
            }
        }

        if ($hasFiniteDiskCap && $allocatedDisk > $profile->max_disk_mb) {
            throw ValidationException::withMessages([
                'package_id' => "Reseller disk pool exceeded: allocated disk ({$allocatedDisk} MB) exceeds pool limit ({$profile->max_disk_mb} MB).",
            ]);
        }

        if ($hasFiniteBandwidthCap && $allocatedBandwidth > $profile->max_bandwidth_mb) {
            throw ValidationException::withMessages([
                'package_id' => "Reseller bandwidth pool exceeded: allocated bandwidth ({$allocatedBandwidth} MB) exceeds pool limit ({$profile->max_bandwidth_mb} MB).",
            ]);
        }
    }

    /**
     * @param  array{disk_mb?: int|float, bandwidth_mb?: int|float}|null  $actualUsageOverride
     *
     * @throws ValidationException
     */
    private function assertOversellingPoolCapacity(
        User $reseller,
        ResellerProfile $profile,
        ?array $actualUsageOverride = null,
    ): void {
        $hasFiniteDiskCap = $profile->max_disk_mb !== null && $profile->max_disk_mb > 0;
        $hasFiniteBandwidthCap = $profile->max_bandwidth_mb !== null && $profile->max_bandwidth_mb > 0;

        if (! $hasFiniteDiskCap && ! $hasFiniteBandwidthCap) {
            return;
        }

        $childUsernames = $reseller->childUsers()->pluck('username')->all();
        $actual = $this->resolveActualUsage($childUsernames, $actualUsageOverride, failClosed: true);

        if ($hasFiniteDiskCap && $actual['disk_mb'] >= $profile->max_disk_mb) {
            throw ValidationException::withMessages([
                'package_id' => "Reseller actual disk usage ({$actual['disk_mb']} MB) has reached pool limit ({$profile->max_disk_mb} MB).",
            ]);
        }

        if ($hasFiniteBandwidthCap && $actual['bandwidth_mb'] >= $profile->max_bandwidth_mb) {
            throw ValidationException::withMessages([
                'package_id' => "Reseller actual bandwidth usage ({$actual['bandwidth_mb']} MB) has reached pool limit ({$profile->max_bandwidth_mb} MB).",
            ]);
        }
    }

    /**
     * @param  list<string>  $childUsernames
     * @param  array{disk_mb?: int|float, bandwidth_mb?: int|float}|null  $actualUsageOverride
     * @return array{disk_mb: int, bandwidth_mb: int}
     */
    private function resolveActualUsage(array $childUsernames, ?array $actualUsageOverride = null, bool $failClosed = false): array
    {
        if ($actualUsageOverride !== null) {
            return [
                'disk_mb' => (int) ceil((float) ($actualUsageOverride['disk_mb'] ?? 0)),
                'bandwidth_mb' => (int) ceil((float) ($actualUsageOverride['bandwidth_mb'] ?? 0)),
            ];
        }

        if ($childUsernames === []) {
            return ['disk_mb' => 0, 'bandwidth_mb' => 0];
        }

        $diskBytes = 0;
        $bandwidthMb = 0;

        try {
            $driver = $this->userDriver ?? app(UserDriverInterface::class);
            $lookup = array_flip($childUsernames);

            foreach ($driver->listUsers() as $item) {
                $uname = (string) ($item['username'] ?? '');
                if (isset($lookup[$uname])) {
                    $diskBytes += (int) ($item['disk_usage_bytes'] ?? ($item['used_bytes'] ?? 0));
                    $bandwidthMb += (int) ($item['bandwidth_usage_mb'] ?? 0);
                }
            }
        } catch (\Throwable) {
            if ($failClosed) {
                throw ValidationException::withMessages([
                    'package_id' => 'Unable to verify reseller pool usage telemetry. Please try again.',
                ]);
            }
            // If CLI stats fail on UI listing pages, fall back to 0 rather than crashing
        }

        return [
            'disk_mb' => (int) ceil($diskBytes / (1024 * 1024)),
            'bandwidth_mb' => $bandwidthMb,
        ];
    }

    /**
     * Fail closed if a reseller has no ResellerProfile row.
     *
     * @throws ValidationException
     */
    private function requireProfile(User $reseller, string $field): ResellerProfile
    {
        $reseller->loadMissing('resellerProfile');

        $profile = $reseller->resellerProfile;
        if (! $profile instanceof ResellerProfile) {
            throw ValidationException::withMessages([
                $field => 'Reseller account is missing a configured reseller profile.',
            ]);
        }

        return $profile;
    }
}
