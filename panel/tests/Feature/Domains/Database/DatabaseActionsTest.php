<?php

namespace Tests\Feature\Domains\Database;

use App\Domains\Database\Actions\ChangeDatabaseUserPasswordAction;
use App\Domains\Database\Actions\CreateDatabaseAction;
use App\Domains\Database\Actions\CreateDatabaseUserAction;
use App\Domains\Database\Actions\DeleteDatabaseAction;
use App\Domains\Database\Actions\DeleteDatabaseUserAction;
use App\Domains\Database\Actions\GrantDatabaseAccessAction;
use App\Domains\Database\Contracts\DatabaseDriverInterface;
use App\Domains\Database\Infrastructure\CliDatabaseAdapter;
use App\Domains\Database\Listeners\CleanupUserDatabasesListener;
use App\Domains\Database\Models\Database;
use App\Domains\Database\Models\DatabaseUser;
use App\Domains\Database\ValueObjects\DatabaseName;
use App\Domains\Database\ValueObjects\DatabaseUsername;
use App\Domains\HostingPlans\Enums\PanelFeature;
use App\Domains\HostingPlans\Models\Package;
use App\Domains\Identity\Events\UserDeleted;
use App\Domains\Identity\Models\User;
use App\Support\Cli\LcCliService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Mockery;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class DatabaseActionsTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Database $database;

    protected DatabaseUser $databaseUser;

    protected function setUp(): void
    {
        parent::setUp();

        $package = Package::create([
            'name' => 'Basic',
            'disk_quota_mb' => 1000,
            'bandwidth_mb' => 5000,
            'max_domains' => 5,
            'max_subdomains' => 5,
            'max_databases' => 2,
            'max_ftp_accounts' => 2,
        ]);

        $this->user = User::factory()->create([
            'package_id' => $package->id,
            'username' => 'testuser',
        ]);

        $this->database = Database::forceCreate([
            'user_id' => $this->user->id,
            'db_name' => 'testuser_app',
            'size_bytes' => 0,
        ]);

        $this->databaseUser = DatabaseUser::forceCreate([
            'user_id' => $this->user->id,
            'database_id' => $this->database->id,
            'db_username' => 'testuser_dbuser',
            'host' => 'localhost',
        ]);
    }

    public function test_create_database_action(): void
    {
        $driverMock = Mockery::mock(DatabaseDriverInterface::class);
        $driverMock->shouldReceive('createDatabase')
            ->once()
            ->with(Mockery::on(fn (DatabaseName $n) => $n->value === 'testuser_newdb'))
            ->andReturn(['status' => 'success']);

        $action = new CreateDatabaseAction($driverMock);
        $created = $action->handle(DatabaseName::fromString('testuser_newdb'), $this->user, $this->user);

        $this->assertInstanceOf(Database::class, $created);
        $this->assertDatabaseHas('databases', ['db_name' => 'testuser_newdb', 'user_id' => $this->user->id]);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $this->user->id,
            'action' => 'db.create',
        ]);
    }

    public function test_delete_database_action(): void
    {
        $driverMock = Mockery::mock(DatabaseDriverInterface::class);
        $driverMock->shouldReceive('deleteDatabase')
            ->once()
            ->with(Mockery::on(fn (DatabaseName $n) => $n->value === 'testuser_app'))
            ->andReturn([]);

        $action = new DeleteDatabaseAction($driverMock);
        $action->handle($this->database, $this->user);

        $this->assertDatabaseMissing('databases', ['id' => $this->database->id]);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $this->user->id,
            'action' => 'db.delete',
        ]);
    }

    public function test_delete_protected_database_fails(): void
    {
        $protectedDb = Database::forceCreate([
            'user_id' => $this->user->id,
            'db_name' => 'mysql',
            'size_bytes' => 0,
        ]);

        $driverMock = Mockery::mock(DatabaseDriverInterface::class);
        $driverMock->shouldNotReceive('deleteDatabase');

        $action = new DeleteDatabaseAction($driverMock);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Database 'mysql' is a protected system database.");

        $action->handle($protectedDb, $this->user);
    }

    public function test_create_database_user_action_with_grant(): void
    {
        $driverMock = Mockery::mock(DatabaseDriverInterface::class);
        $driverMock->shouldReceive('createUser')
            ->once()
            ->with(Mockery::on(fn (DatabaseUsername $u) => $u->value === 'testuser_alice'), 'secret1234')
            ->andReturn([]);
        $driverMock->shouldReceive('grantUser')
            ->once()
            ->with(
                Mockery::on(fn (DatabaseUsername $u) => $u->value === 'testuser_alice'),
                Mockery::on(fn (DatabaseName $n) => $n->value === 'testuser_app')
            )
            ->andReturn([]);

        $action = new CreateDatabaseUserAction($driverMock);
        $created = $action->handle(
            DatabaseUsername::fromString('testuser_alice'),
            'secret1234',
            $this->user,
            $this->user,
            $this->database->id
        );

        $this->assertInstanceOf(DatabaseUser::class, $created);
        $this->assertDatabaseHas('database_users', [
            'db_username' => 'testuser_alice',
            'database_id' => $this->database->id,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $this->user->id,
            'action' => 'db_user.create',
        ]);
    }

    public function test_delete_database_user_action(): void
    {
        $driverMock = Mockery::mock(DatabaseDriverInterface::class);
        $driverMock->shouldReceive('deleteUser')
            ->once()
            ->with(Mockery::on(fn (DatabaseUsername $u) => $u->value === 'testuser_dbuser'))
            ->andReturn([]);

        $action = new DeleteDatabaseUserAction($driverMock);
        $action->handle($this->databaseUser, $this->user);

        $this->assertDatabaseMissing('database_users', ['id' => $this->databaseUser->id]);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $this->user->id,
            'action' => 'db_user.delete',
        ]);
    }

    public function test_grant_database_access_action(): void
    {
        $driverMock = Mockery::mock(DatabaseDriverInterface::class);
        $driverMock->shouldReceive('grantUser')
            ->once()
            ->with(
                Mockery::on(fn (DatabaseUsername $u) => $u->value === 'testuser_dbuser'),
                Mockery::on(fn (DatabaseName $n) => $n->value === 'testuser_app')
            )
            ->andReturn([]);

        $action = new GrantDatabaseAccessAction($driverMock);
        $action->handle(DatabaseUsername::fromString('testuser_dbuser'), $this->database, $this->user);

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $this->user->id,
            'action' => 'db_user.grant',
        ]);
    }

    public function test_change_database_user_password_action(): void
    {
        $driverMock = Mockery::mock(DatabaseDriverInterface::class);
        $driverMock->shouldReceive('changePassword')
            ->once()
            ->with(Mockery::on(fn (DatabaseUsername $u) => $u->value === 'testuser_dbuser'), 'newpassword123')
            ->andReturn([]);

        $action = new ChangeDatabaseUserPasswordAction($driverMock);
        $action->handle($this->databaseUser, 'newpassword123', $this->user);

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $this->user->id,
            'action' => 'db_user.password',
        ]);
    }

    public function test_roundcube_is_recognized_as_protected_database(): void
    {
        $this->assertTrue(DatabaseName::fromString('roundcube')->isProtected());
    }

    public function test_create_database_user_action_enforces_feature_gate(): void
    {
        $this->user->package->update([
            'features' => [PanelFeature::Databases->value => false],
        ]);
        $this->user->refresh();

        $driverMock = Mockery::mock(DatabaseDriverInterface::class);
        $driverMock->shouldNotReceive('createUser');

        $action = new CreateDatabaseUserAction($driverMock);

        $this->expectException(HttpException::class);
        $this->expectExceptionMessage("Feature 'MySQL Databases' is not enabled");

        $action->handle(
            DatabaseUsername::fromString('testuser_blocked'),
            'secret1234',
            $this->user,
            $this->user
        );
    }

    public function test_grant_database_access_revokes_previous_database_on_reassignment(): void
    {
        $secondDb = Database::forceCreate([
            'user_id' => $this->user->id,
            'db_name' => 'testuser_second',
            'size_bytes' => 0,
        ]);

        $driverMock = Mockery::mock(DatabaseDriverInterface::class);
        $driverMock->shouldReceive('revokeUser')
            ->once()
            ->with(
                Mockery::on(fn (DatabaseUsername $u) => $u->value === 'testuser_dbuser'),
                Mockery::on(fn (DatabaseName $n) => $n->value === 'testuser_app')
            )
            ->andReturn([]);
        $driverMock->shouldReceive('grantUser')
            ->once()
            ->with(
                Mockery::on(fn (DatabaseUsername $u) => $u->value === 'testuser_dbuser'),
                Mockery::on(fn (DatabaseName $n) => $n->value === 'testuser_second')
            )
            ->andReturn([]);

        $action = new GrantDatabaseAccessAction($driverMock);
        $action->handle(DatabaseUsername::fromString('testuser_dbuser'), $secondDb, $this->user);

        $this->databaseUser->refresh();
        $this->assertSame($secondDb->id, $this->databaseUser->database_id);
    }

    public function test_cleanup_user_databases_listener_deprovisions_mariadb_users_and_non_protected_databases(): void
    {
        Database::forceCreate([
            'user_id' => $this->user->id,
            'db_name' => 'roundcube',
            'size_bytes' => 0,
        ]);

        $driverMock = Mockery::mock(DatabaseDriverInterface::class);
        $driverMock->shouldReceive('deleteUser')
            ->once()
            ->with(Mockery::on(fn (DatabaseUsername $u) => $u->value === 'testuser_dbuser'))
            ->andReturn([]);
        $driverMock->shouldReceive('deleteDatabase')
            ->once()
            ->with(Mockery::on(fn (DatabaseName $n) => $n->value === 'testuser_app'))
            ->andReturn([]);

        $listener = new CleanupUserDatabasesListener($driverMock);
        $listener->handle(new UserDeleted($this->user->id, $this->user->username));

        $this->assertDatabaseMissing('databases', ['user_id' => $this->user->id]);
        $this->assertDatabaseMissing('database_users', ['user_id' => $this->user->id]);
    }

    public function test_cli_database_adapter_uses_password_stdin_and_revoke(): void
    {
        $cliMock = Mockery::mock(LcCliService::class);
        $cliMock->shouldReceive('run')
            ->once()
            ->with('db', ['create-user', 'testuser_u1', '--password-stdin'], "Abcd1234\\' ; SELECT 1; -- \n")
            ->andReturn(['status' => 'success', 'data' => []]);
        $cliMock->shouldReceive('run')
            ->once()
            ->with('db', ['password', 'testuser_u1', '--password-stdin'], "NewPass\\'123\n")
            ->andReturn(['status' => 'success', 'data' => []]);
        $cliMock->shouldReceive('run')
            ->once()
            ->with('db', ['revoke', 'testuser_u1', 'testuser_app'])
            ->andReturn(['status' => 'success', 'data' => []]);

        $adapter = new CliDatabaseAdapter($cliMock);
        $adapter->createUser(DatabaseUsername::fromString('testuser_u1'), "Abcd1234\\' ; SELECT 1; -- ");
        $adapter->changePassword(DatabaseUsername::fromString('testuser_u1'), "NewPass\\'123");
        $adapter->revokeUser(DatabaseUsername::fromString('testuser_u1'), DatabaseName::fromString('testuser_app'));
    }
}
