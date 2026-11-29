<?php

declare(strict_types=1);

namespace App\Http\Controllers\Identity;

use App\Domains\HostingPlans\Enums\PanelFeature;
use App\Domains\Identity\Acl\Enums\ResellerPermission;
use App\Domains\Identity\Acl\Models\ResellerAclProfile;
use App\Domains\Identity\Acl\ResellerPoolGate;
use App\Domains\Identity\Actions\ReassignResellerUsersAction;
use App\Domains\Identity\Actions\UpsertResellerProfileAction;
use App\Domains\Identity\Enums\UserRole;
use App\Domains\Identity\Models\User;
use App\Domains\Shared\Contracts\ModuleRegistryQueryInterface;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

class ResellerController extends Controller
{
    public function __construct(
        private readonly ResellerPoolGate $poolGate,
        private readonly ModuleRegistryQueryInterface $moduleRegistry,
    ) {}

    public function index(): Response
    {
        $resellers = User::query()
            ->where('role', UserRole::Reseller->value)
            ->with(['resellerProfile.aclProfile', 'package:id,name'])
            ->withCount('childUsers')
            ->latest()
            ->get()
            ->map(function (User $reseller): array {
                $profile = $reseller->resellerProfile;
                $usage = $this->poolGate->summarizeUsage($reseller);

                return [
                    'id' => $reseller->id,
                    'username' => $reseller->username,
                    'name' => $reseller->name,
                    'email' => $reseller->email,
                    'status' => $reseller->status ?? 'active',
                    'package_name' => $reseller->package?->name,
                    'child_users_count' => $reseller->child_users_count,
                    'profile' => $profile ? [
                        'id' => $profile->id,
                        'acl_profile_id' => $profile->acl_profile_id,
                        'acl_profile_name' => $profile->aclProfile?->name,
                        'permission_overrides' => $profile->permission_overrides ?? ['grant' => [], 'revoke' => []],
                        'allowed_features' => $profile->resolvedAllowedFeatures(),
                        'max_users' => $profile->max_users,
                        'max_disk_mb' => $profile->max_disk_mb,
                        'max_bandwidth_mb' => $profile->max_bandwidth_mb,
                        'allow_overselling' => (bool) $profile->allow_overselling,
                    ] : null,
                    'usage' => $usage,
                ];
            })
            ->values()
            ->all();

        $eligibleUsers = User::query()
            ->where('role', UserRole::User->value)
            ->whereNull('reseller_id')
            ->orderBy('username')
            ->get(['id', 'username', 'name', 'email']);

        $aclProfiles = ResellerAclProfile::query()
            ->withCount('resellerProfiles')
            ->orderBy('id')
            ->get();

        $activeModules = [];
        foreach (PanelFeature::cases() as $feature) {
            $moduleKey = $feature->requiredModule();
            if ($moduleKey !== null && ! array_key_exists($moduleKey, $activeModules)) {
                $activeModules[$moduleKey] = $this->moduleRegistry->isActive($moduleKey);
            }
        }

        return Inertia::render('Identity/Resellers/Index', [
            'resellers' => $resellers,
            'eligibleUsers' => $eligibleUsers,
            'aclProfiles' => $aclProfiles,
            'permissionCatalog' => ResellerPermission::catalog(),
            'featureCatalog' => PanelFeature::catalog(),
            'activeModules' => $activeModules,
        ]);
    }

    public function upsert(Request $request, User $user, UpsertResellerProfileAction $action): RedirectResponse
    {
        $validated = $request->validate([
            'acl_profile_id' => ['nullable', 'integer', 'exists:reseller_acl_profiles,id'],
            'permission_overrides' => ['nullable', 'array'],
            'permission_overrides.grant' => ['nullable', 'array'],
            'permission_overrides.grant.*' => ['string', Rule::in(ResellerPermission::values())],
            'permission_overrides.revoke' => ['nullable', 'array'],
            'permission_overrides.revoke.*' => ['string', Rule::in(ResellerPermission::values())],
            'allowed_features' => ['nullable', 'array'],
            'allowed_features.*' => ['boolean'],
            'max_users' => ['nullable', 'integer', 'min:-1', 'max:100000'],
            'max_disk_mb' => ['nullable', 'integer', 'min:0', 'max:104857600'],
            'max_bandwidth_mb' => ['nullable', 'integer', 'min:0', 'max:1048576000'],
            'allow_overselling' => ['required', 'boolean'],
        ]);

        try {
            $action->handle($user, $validated, $request->user(), $request->ip());
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('resellers.index')
            ->with('success', "Reseller configuration saved for '{$user->username}'.");
    }

    public function reassign(Request $request, User $reseller, ReassignResellerUsersAction $action): RedirectResponse
    {
        $validated = $request->validate([
            'target_reseller_id' => ['nullable', 'integer', 'exists:users,id'],
        ]);

        $targetReseller = ! empty($validated['target_reseller_id'])
            ? User::query()->findOrFail((int) $validated['target_reseller_id'])
            : null;

        try {
            $count = $action->handle(
                fromReseller: $reseller,
                toReseller: $targetReseller,
                actor: $request->user(),
                ipAddress: $request->ip(),
            );
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        $destination = $targetReseller ? "reseller '{$targetReseller->username}'" : 'root (Admin)';

        return redirect()->route('resellers.index')
            ->with('success', "Reassigned {$count} child user(s) from '{$reseller->username}' to {$destination}.");
    }

    public function storeAclProfile(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80', 'unique:reseller_acl_profiles,name'],
            'description' => ['nullable', 'string', 'max:500'],
            'permissions' => ['required', 'array'],
            'permissions.*' => ['string', Rule::in(ResellerPermission::values())],
        ]);

        $slug = Str::slug($validated['name']);
        if (ResellerAclProfile::query()->where('slug', $slug)->exists()) {
            $slug .= '-'.Str::lower(Str::random(4));
        }

        ResellerAclProfile::create([
            'name' => $validated['name'],
            'slug' => $slug,
            'description' => $validated['description'] ?? null,
            'permissions' => array_values(array_unique($validated['permissions'])),
            'is_system' => false,
        ]);

        return redirect()->route('resellers.index')
            ->with('success', "ACL profile '{$validated['name']}' created.");
    }

    public function updateAclProfile(Request $request, ResellerAclProfile $profile): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80', Rule::unique('reseller_acl_profiles', 'name')->ignore($profile->id)],
            'description' => ['nullable', 'string', 'max:500'],
            'permissions' => ['required', 'array'],
            'permissions.*' => ['string', Rule::in(ResellerPermission::values())],
        ]);

        $profile->update([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'permissions' => array_values(array_unique($validated['permissions'])),
        ]);

        return redirect()->route('resellers.index')
            ->with('success', "ACL profile '{$profile->name}' updated.");
    }
}
