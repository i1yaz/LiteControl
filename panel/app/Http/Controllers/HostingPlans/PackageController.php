<?php

namespace App\Http\Controllers\HostingPlans;

use App\Domains\HostingPlans\Actions\CreatePackageAction;
use App\Domains\HostingPlans\Actions\DeletePackageAction;
use App\Domains\HostingPlans\Actions\UpdatePackageAction;
use App\Domains\HostingPlans\Enums\PanelFeature;
use App\Domains\HostingPlans\Models\Package;
use App\Domains\HostingPlans\ValueObjects\PackageName;
use App\Domains\HostingPlans\ValueObjects\ResourceQuotas;
use App\Domains\Shared\Contracts\ModuleRegistryQueryInterface;
use App\Http\Controllers\Controller;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

class PackageController extends Controller
{
    public function __construct(
        private readonly CreatePackageAction $createPackage,
        private readonly UpdatePackageAction $updatePackage,
        private readonly DeletePackageAction $deletePackage,
        private readonly ModuleRegistryQueryInterface $moduleRegistry,
    ) {}

    /**
     * Display a listing of hosting packages visible to the actor.
     */
    public function index(Request $request): Response
    {
        $actor = $request->user();
        $packages = Package::visibleTo($actor)->withCount('users')->latest()->get();

        $activeModules = [];
        foreach (PanelFeature::cases() as $feature) {
            $moduleKey = $feature->requiredModule();
            if ($moduleKey !== null && ! array_key_exists($moduleKey, $activeModules)) {
                $activeModules[$moduleKey] = $this->moduleRegistry->isActive($moduleKey);
            }
        }

        return Inertia::render('HostingPlans/Index', [
            'packages' => $packages,
            'availableFeatures' => PanelFeature::catalog(),
            'activeModules' => $activeModules,
            'canManagePackages' => $actor->can('create', Package::class),
        ]);
    }

    /**
     * Store a newly created hosting package.
     */
    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:50'],
            'disk_quota_mb' => ['required', 'integer', 'min:0', 'max:1048576'],
            'bandwidth_mb' => ['required', 'integer', 'min:0', 'max:10485760'],
            'max_domains' => ['required', 'integer', 'min:1', 'max:1000'],
            'max_subdomains' => ['required', 'integer', 'min:0', 'max:1000'],
            'max_databases' => ['required', 'integer', 'min:0', 'max:1000'],
            'max_ftp_accounts' => ['required', 'integer', 'min:0', 'max:1000'],
            'max_email_accounts' => ['required', 'integer', 'min:0', 'max:1000'],
            'features' => ['nullable', 'array'],
            'features.*' => ['boolean'],
        ]);

        $package = $this->createPackage->handle(
            name: new PackageName($validated['name']),
            quotas: ResourceQuotas::fromArray($validated),
            actorId: Auth::id(),
            ipAddress: $request->ip(),
            features: $validated['features'] ?? null,
            actor: $request->user(),
        );

        return redirect()->route('packages.index')->with('success', "Package '{$package->name}' created.");
    }

    /**
     * Update the specified hosting package.
     */
    public function update(Request $request, Package $package): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:50'],
            'disk_quota_mb' => ['required', 'integer', 'min:0', 'max:1048576'],
            'bandwidth_mb' => ['required', 'integer', 'min:0', 'max:10485760'],
            'max_domains' => ['required', 'integer', 'min:1', 'max:1000'],
            'max_subdomains' => ['required', 'integer', 'min:0', 'max:1000'],
            'max_databases' => ['required', 'integer', 'min:0', 'max:1000'],
            'max_ftp_accounts' => ['required', 'integer', 'min:0', 'max:1000'],
            'max_email_accounts' => ['required', 'integer', 'min:0', 'max:1000'],
            'features' => ['nullable', 'array'],
            'features.*' => ['boolean'],
        ]);

        $this->updatePackage->handle(
            package: $package,
            name: new PackageName($validated['name']),
            quotas: ResourceQuotas::fromArray($validated),
            actorId: Auth::id(),
            ipAddress: $request->ip(),
            features: $validated['features'] ?? null,
            actor: $request->user(),
        );

        return redirect()->route('packages.index')->with('success', "Package '{$package->name}' updated.");
    }

    /**
     * Remove the specified package from storage.
     */
    public function destroy(Request $request, Package $package): RedirectResponse
    {
        try {
            $name = $this->deletePackage->handle($package, Auth::id(), $request->ip());
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('packages.index')->with('success', "Package '{$name}' deleted.");
    }
}
