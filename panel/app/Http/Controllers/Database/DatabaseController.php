<?php

namespace App\Http\Controllers\Database;

use App\Domains\Database\Actions\ChangeDatabaseUserPasswordAction;
use App\Domains\Database\Actions\CreateDatabaseAction;
use App\Domains\Database\Actions\CreateDatabaseUserAction;
use App\Domains\Database\Actions\DeleteDatabaseAction;
use App\Domains\Database\Actions\DeleteDatabaseUserAction;
use App\Domains\Database\Actions\GrantDatabaseAccessAction;
use App\Domains\Database\Contracts\DatabaseDriverInterface;
use App\Domains\Database\Models\Database;
use App\Domains\Database\Models\DatabaseUser;
use App\Domains\Database\ValueObjects\DatabaseName;
use App\Domains\Database\ValueObjects\DatabaseUsername;
use App\Domains\Identity\Acl\Enums\ResellerPermission;
use App\Domains\Identity\Acl\Enums\TeamPermission;
use App\Domains\Identity\Models\User;
use App\Domains\WebServer\Models\Domain;
use App\Exceptions\System\LcCliException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Database\StoreDatabaseRequest;
use App\Http\Requests\Database\StoreDatabaseUserRequest;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

class DatabaseController extends Controller
{
    public function __construct(
        protected DatabaseDriverInterface $databaseDriver
    ) {}

    /**
     * Display a listing of databases and database users.
     */
    public function index(Request $request): Response
    {
        $user = Auth::user();

        $databases = Database::with(['user:id,username', 'domain:id,domain', 'users'])
            ->visibleTo($user)
            ->latest()
            ->get();

        $dbUsers = DatabaseUser::with(['user:id,username', 'database:id,db_name'])
            ->visibleTo($user)
            ->latest()
            ->get();

        // Fetch real-time sizes from DatabaseDriverInterface, scoped strictly to visible databases
        $visibleDbNames = array_flip($databases->pluck('db_name')->all());
        $liveDbMap = [];
        try {
            $cliData = $this->databaseDriver->listDatabases();
            foreach ($cliData as $dbItem) {
                $name = $dbItem['name'] ?? '';
                if ($name === '' || ! isset($visibleDbNames[$name])) {
                    continue;
                }

                $liveDbMap[$name] = [
                    'size_bytes' => $dbItem['size_bytes'] ?? 0,
                    'size_human' => $dbItem['size_human'] ?? '0 B',
                    'tables' => $dbItem['tables'] ?? 0,
                ];
            }
        } catch (\Throwable $e) {
            // Keep empty map if listing fails
        }

        $domains = Domain::query()
            ->visibleTo($user)
            ->orderBy('domain')
            ->get(['id', 'domain', 'user_id']);

        return Inertia::render('Database/Index', [
            'databases' => $databases,
            'dbUsers' => $dbUsers,
            'liveDbMap' => $liveDbMap,
            'domains' => $domains,
            'users' => $user->can('viewAny', User::class) ? User::visibleTo($user)->where('role', 'user')->get(['id', 'username', 'name']) : [],
        ]);
    }

    /**
     * Store a newly created database.
     */
    public function store(StoreDatabaseRequest $request, CreateDatabaseAction $createDatabaseAction)
    {
        $validated = $request->validated();
        $context = $request->tenantContext('user_id', ResellerPermission::DatabasesManage, TeamPermission::DatabasesManage);
        $targetUser = $context->owner->loadMissing('package');

        // Standardize db name with username prefix if not already prefixed
        $prefix = $targetUser->username.'_';
        $finalDbName = str_starts_with($validated['db_name'], $prefix)
            ? $validated['db_name']
            : $prefix.$validated['db_name'];

        if (Database::where('db_name', $finalDbName)->exists()) {
            return back()->withErrors(['db_name' => "Database '{$finalDbName}' already exists."]);
        }

        try {
            $createDatabaseAction->handle(
                dbName: DatabaseName::fromString($finalDbName),
                targetUser: $targetUser,
                actor: $context->actor,
                domainId: ! empty($validated['domain_id']) ? (int) $validated['domain_id'] : null,
                ipAddress: $request->ip()
            );
        } catch (InvalidArgumentException|LcCliException $e) {
            return back()->withErrors(['db_name' => 'Failed to create database: '.$e->getMessage()]);
        }

        return redirect()->route('databases.index')->with('success', "Database '{$finalDbName}' created successfully.");
    }

    /**
     * Delete a database.
     */
    public function destroy(Request $request, Database $database, DeleteDatabaseAction $deleteDatabaseAction)
    {
        Gate::authorize('delete', $database);

        $name = $database->db_name;

        try {
            $deleteDatabaseAction->handle($database, $request->user(), $request->ip());
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        } catch (LcCliException $e) {
            return back()->with('error', 'Failed to delete database: '.$e->getMessage());
        }

        return redirect()->route('databases.index')->with('success', "Database '{$name}' deleted successfully.");
    }

    /**
     * Store a database user.
     */
    public function storeUser(StoreDatabaseUserRequest $request, CreateDatabaseUserAction $createDatabaseUserAction)
    {
        $validated = $request->validated();
        $context = $request->tenantContext('user_id', ResellerPermission::DatabasesManage, TeamPermission::DatabasesManage);
        $targetUser = $context->owner;

        $prefix = $targetUser->username.'_';
        $finalDbUser = str_starts_with($validated['username'], $prefix)
            ? $validated['username']
            : $prefix.$validated['username'];

        if (DatabaseUser::where('db_username', $finalDbUser)->exists()) {
            return back()->withErrors(['username' => "Database user '{$finalDbUser}' already exists."]);
        }

        try {
            $createDatabaseUserAction->handle(
                username: DatabaseUsername::fromString($finalDbUser),
                password: $validated['password'],
                targetUser: $targetUser,
                actor: $context->actor,
                databaseId: ! empty($validated['database_id']) ? (int) $validated['database_id'] : null,
                ipAddress: $request->ip()
            );
        } catch (InvalidArgumentException|LcCliException $e) {
            return back()->withErrors(['username' => 'Failed to create DB user: '.$e->getMessage()]);
        }

        return redirect()->route('databases.index')->with('success', "Database user '{$finalDbUser}' created successfully.");
    }

    /**
     * Grant database user privileges to a database.
     */
    public function grantPrivileges(Request $request, GrantDatabaseAccessAction $grantDatabaseAccessAction)
    {
        $validated = $request->validate([
            'db_username' => ['required', 'string'],
            'database_id' => ['required', 'integer'],
        ]);

        $database = Database::find($validated['database_id']);
        $dbUser = DatabaseUser::where('db_username', $validated['db_username'])->first();

        if (! $database instanceof Database || ! $dbUser instanceof DatabaseUser) {
            throw new AuthorizationException('You are not authorized to manage the specified database resources.');
        }

        Gate::authorize('update', $database);
        Gate::authorize('update', $dbUser);

        try {
            $grantDatabaseAccessAction->handle(
                DatabaseUsername::fromString($validated['db_username']),
                $database,
                $request->user(),
                $request->ip()
            );
        } catch (InvalidArgumentException|LcCliException $e) {
            return back()->with('error', 'Failed to grant privileges: '.$e->getMessage());
        }

        return back()->with('success', "Granted '{$validated['db_username']}' full privileges on '{$database->db_name}'.");
    }

    /**
     * Update database user password.
     */
    public function updatePassword(
        Request $request,
        DatabaseUser $dbUser,
        ChangeDatabaseUserPasswordAction $changePasswordAction
    ) {
        Gate::authorize('update', $dbUser);

        $validated = $request->validate([
            'password' => ['required', 'string', 'min:8', 'not_regex:/\x00/'],
        ]);

        try {
            $changePasswordAction->handle($dbUser, $validated['password'], $request->user(), $request->ip());

            return back()->with('success', "Password for DB user '{$dbUser->db_username}' updated.");
        } catch (LcCliException $e) {
            return back()->with('error', 'Failed to update password: '.$e->getMessage());
        }
    }

    /**
     * Delete a database user.
     */
    public function destroyUser(
        Request $request,
        DatabaseUser $dbUser,
        DeleteDatabaseUserAction $deleteDatabaseUserAction
    ) {
        Gate::authorize('delete', $dbUser);

        $name = $dbUser->db_username;

        try {
            $deleteDatabaseUserAction->handle($dbUser, $request->user(), $request->ip());
        } catch (LcCliException $e) {
            return back()->with('error', 'Failed to delete database user: '.$e->getMessage());
        }

        return redirect()->route('databases.index')->with('success', "Database user '{$name}' deleted.");
    }

    /**
     * Issue a short-lived single-use SSO token via HttpOnly cookie and redirect to phpMyAdmin signon.
     */
    public function phpmyadminSso(Request $request)
    {
        Gate::authorize('access-phpmyadmin-sso');

        $tmpDir = rtrim((string) env('PMA_TMP_DIR', '/usr/local/litecontrol/phpmyadmin/tmp'), '/');
        if (! is_dir($tmpDir)) {
            abort(503, 'phpMyAdmin is not configured on this server.');
        }

        $token = bin2hex(random_bytes(32));
        $tokenFile = $tmpDir.'/sso_'.$token;

        if (@file_put_contents($tokenFile, (string) time()) === false) {
            abort(500, 'Unable to initialize phpMyAdmin SSO session.');
        }

        @chmod($tokenFile, 0600);

        $ssoCookie = cookie(
            name: 'lc_pma_sso_token',
            value: $token,
            minutes: 1,
            path: '/phpmyadmin',
            domain: null,
            secure: $request->isSecure(),
            httpOnly: true,
            raw: false,
            sameSite: 'strict',
        );

        return redirect()->away('/phpmyadmin/signon.php')->withCookie($ssoCookie);
    }
}
