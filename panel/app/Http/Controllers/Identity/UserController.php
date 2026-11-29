<?php

namespace App\Http\Controllers\Identity;

use App\Domains\HostingPlans\Models\Package;
use App\Domains\Identity\Actions\CreateUserAction;
use App\Domains\Identity\Actions\DeleteUserAction;
use App\Domains\Identity\Actions\SetUserPhpCliVersionAction;
use App\Domains\Identity\Actions\SuspendUserAction;
use App\Domains\Identity\Actions\UnsuspendUserAction;
use App\Domains\Identity\Actions\UpdateUserAction;
use App\Domains\Identity\Contracts\UserDriverInterface;
use App\Domains\Identity\Exceptions\PhpCliUpdateFailedException;
use App\Domains\Identity\Models\User;
use App\Domains\Identity\ValueObjects\PhpCliVersion;
use App\Domains\PhpRuntime\Queries\InstalledPhpVersionsQuery;
use App\Domains\PhpRuntime\ValueObjects\PhpVersion;
use App\Exceptions\System\LcCliException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Identity\UpdatePhpCliVersionRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class UserController extends Controller
{
    public function __construct(
        protected UserDriverInterface $userDriver
    ) {}

    /**
     * Display a listing of hosting users.
     */
    public function index(Request $request, InstalledPhpVersionsQuery $installedPhpVersions): Response
    {
        $search = $request->input('search');

        $usersQuery = User::with(['package'])
            ->withCount(['domains', 'databases'])
            ->where('role', 'user');

        if ($search) {
            $usersQuery->where(function ($q) use ($search) {
                $q->where('username', 'like', "%{$search}%")
                    ->orWhere('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        $users = $usersQuery->latest()->paginate(15)->withQueryString();

        // Fetch real-time disk usage via UserDriverInterface
        $cliUsers = $this->userDriver->listUsers();
        $diskUsageMap = [];
        foreach ($cliUsers as $item) {
            $diskUsageMap[$item['username'] ?? ''] = [
                'disk_usage_bytes' => $item['disk_usage_bytes'] ?? 0,
                'disk_usage_human' => $item['disk_usage_human'] ?? '0 B',
                'is_locked' => $item['is_locked'] ?? false,
            ];
        }

        return Inertia::render('Identity/Users/Index', [
            'users' => $users,
            'diskUsageMap' => $diskUsageMap,
            'filters' => [
                'search' => $search,
            ],
            'packages' => Package::all(['id', 'name', 'disk_quota_mb']),
            'installedPhpVersions' => $installedPhpVersions->getInstalledVersionStrings(),
        ]);
    }

    /**
     * Show form to create a new user.
     */
    public function create(): Response
    {
        return Inertia::render('Identity/Users/Create', [
            'packages' => Package::all(),
        ]);
    }

    /**
     * Store a newly created hosting user.
     */
    public function store(Request $request, CreateUserAction $createUser)
    {
        $reservedUsers = ['root', 'admin', 'litecontrol', 'www-data', 'nobody', 'vmail', 'mysql', 'redis'];

        $validated = $request->validate([
            'username' => [
                'required',
                'string',
                'min:3',
                'max:16',
                'regex:/^[a-z][a-z0-9_]{2,15}$/',
                'unique:users,username',
                Rule::notIn($reservedUsers),
            ],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8'],
            'package_id' => ['required', 'exists:packages,id'],
            'ssh_public_key' => ['nullable', 'string'],
            'domain' => [
                'nullable',
                'string',
                'regex:/^[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}$/',
                'unique:domains,domain',
            ],
            'public_path' => ['nullable', 'string', 'max:255'],
            'php_version' => ['nullable', 'string', Rule::in(PhpVersion::SUPPORTED)],
            'ssl_enabled' => ['nullable', 'boolean'],
        ]);

        try {
            $result = $createUser->handle($validated, Auth::user(), $request->ip());
        } catch (LcCliException $e) {
            return back()->withErrors([
                'username' => 'System user creation failed: '.$e->getMessage(),
            ]);
        }

        $user = $result['user'];
        $domainCreated = $result['domainCreated'];
        $warning = $result['warning'];

        $msg = $domainCreated
            ? "User '{$user->username}' and primary domain '{$validated['domain']}' created successfully."
            : "User '{$user->username}' created successfully.";

        $redirect = redirect()->route('users.index')->with('success', $msg);
        if ($warning) {
            $redirect->with('warning', $warning);
        }

        return $redirect;
    }

    /**
     * Update an existing hosting user.
     */
    public function update(Request $request, User $user, UpdateUserAction $updateUser)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'password' => ['nullable', 'string', 'min:8'],
            'package_id' => ['required', 'exists:packages,id'],
            'ssh_public_key' => ['nullable', 'string'],
        ]);

        try {
            $updateUser->handle($user, $validated, Auth::user(), $request->ip());
        } catch (LcCliException $e) {
            return back()->with('error', 'Failed to update system user: '.$e->getMessage());
        }

        return back()->with('success', "User '{$user->username}' updated successfully.");
    }

    /**
     * Suspend a hosting user.
     */
    public function suspend(Request $request, User $user, SuspendUserAction $suspendUser)
    {
        try {
            $suspendUser->handle($user, Auth::user(), $request->ip());

            return back()->with('success', "User '{$user->username}' suspended.");
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        } catch (LcCliException $e) {
            return back()->with('error', 'Failed to suspend user: '.$e->getMessage());
        }
    }

    /**
     * Unsuspend a hosting user.
     */
    public function unsuspend(Request $request, User $user, UnsuspendUserAction $unsuspendUser)
    {
        try {
            $unsuspendUser->handle($user, Auth::user(), $request->ip());

            return back()->with('success', "User '{$user->username}' unsuspended.");
        } catch (LcCliException $e) {
            return back()->with('error', 'Failed to unsuspend user: '.$e->getMessage());
        }
    }

    /**
     * Delete a hosting user.
     */
    public function destroy(Request $request, User $user, DeleteUserAction $deleteUser)
    {
        try {
            $username = $user->username;
            $deleteUser->handle($user, Auth::user(), $request->ip());

            return redirect()->route('users.index')->with('success', "User '{$username}' deleted successfully.");
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        } catch (LcCliException $e) {
            return back()->with('error', 'Failed to delete user: '.$e->getMessage());
        }
    }

    /**
     * Impersonate a customer user (Admin Only).
     */
    public function impersonate(Request $request, User $user)
    {
        if ($request->user()->cannot('impersonate', $user)) {
            return back()->with('error', 'Cannot impersonate this user account.');
        }

        $adminId = Auth::id();
        session(['impersonator_id' => $adminId]);

        Auth::login($user);

        return redirect()->route('dashboard')->with('success', "Now impersonating {$user->username}. You can return to admin view anytime.");
    }

    /**
     * Revert back to the admin user session.
     */
    public function revertImpersonation(Request $request)
    {
        $impersonatorId = session('impersonator_id');

        if (! $impersonatorId) {
            return redirect()->route('dashboard');
        }

        $admin = User::findOrFail($impersonatorId);
        session()->forget('impersonator_id');

        Auth::login($admin);

        return redirect()->route('users.index')->with('success', 'Returned to administrator account.');
    }

    /**
     * Update a user's default PHP CLI version.
     */
    public function updatePhpCliVersion(
        UpdatePhpCliVersionRequest $request,
        User $user,
        SetUserPhpCliVersionAction $action
    ) {
        try {
            $version = new PhpCliVersion((string) $request->validated('version'));
            $action->execute($user, $version, Auth::user());

            return back()->with('success', "PHP CLI version updated to {$version->value} for '{$user->username}'.");
        } catch (PhpCliUpdateFailedException $e) {
            return back()->with('error', $e->getMessage());
        }
    }
}
