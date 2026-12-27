<?php

namespace Tests\Feature;

use App\Domains\Backup\Models\Backup;
use App\Domains\Backup\Models\BackupSchedule;
use App\Domains\Database\Models\Database as DbModel;
use App\Domains\Identity\Models\User;
use App\Support\Cli\LcCliService;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DatabaseAndBackupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->seed(DemoDataSeeder::class);
    }

    public function test_user_can_view_databases(): void
    {
        $client = User::where('username', 'client1')->first();

        $response = $this->actingAs($client)->get('/databases');

        $response->assertStatus(200);
        $response->assertInertia(fn (Assert $page) => $page
            ->component('Database/Index')
            ->has('databases')
            ->has('dbUsers')
        );
    }

    public function test_user_can_create_database_with_automatic_prefix(): void
    {
        $client = User::where('username', 'client1')->first();

        $response = $this->actingAs($client)->post('/databases', [
            'db_name' => 'laravelapp',
        ]);

        $response->assertRedirect('/databases');
        $expectedName = 'client1_laravelapp';
        $this->assertDatabaseHas('databases', [
            'db_name' => $expectedName,
            'user_id' => $client->id,
        ]);
    }

    public function test_database_creation_enforces_package_limit(): void
    {
        $client = User::where('username', 'client1')->first();
        $client->package->update(['max_databases' => 1]);

        // Client already has client1_db from seeder
        $response = $this->actingAs($client)->post('/databases', [
            'db_name' => 'extra_db',
        ]);

        $response->assertSessionHasErrors('db_name');
        $this->assertDatabaseMissing('databases', ['db_name' => 'client1_extra_db']);
    }

    public function test_user_cannot_delete_protected_database(): void
    {
        $client = User::where('username', 'client1')->first();
        $protectedDb = DbModel::forceCreate([
            'user_id' => $client->id,
            'db_name' => 'mysql',
            'size_bytes' => 100,
        ]);

        $response = $this->actingAs($client)->delete("/databases/{$protectedDb->id}");
        $response->assertSessionHas('error');
        $this->assertDatabaseHas('databases', ['db_name' => 'mysql']);
    }

    public function test_user_can_delete_their_database(): void
    {
        $client = User::where('username', 'client1')->first();
        $db = DbModel::where('user_id', $client->id)->first();

        $response = $this->actingAs($client)->delete("/databases/{$db->id}");
        $response->assertRedirect('/databases');
        $this->assertDatabaseMissing('databases', ['id' => $db->id]);
    }

    public function test_user_can_create_db_user_and_grant_privileges(): void
    {
        $client = User::where('username', 'client1')->first();
        $db = DbModel::where('user_id', $client->id)->first();

        // 1. Create DB User
        $userRes = $this->actingAs($client)->post('/databases/users', [
            'username' => 'dbclient',
            'password' => 'secretPass1234!',
            'database_id' => $db->id,
        ]);

        $userRes->assertRedirect('/databases');
        $expectedUsername = 'client1_dbclient';
        $this->assertDatabaseHas('database_users', [
            'db_username' => $expectedUsername,
            'user_id' => $client->id,
        ]);

        // 2. Grant privileges
        $grantRes = $this->actingAs($client)->post('/databases/grant', [
            'db_username' => $expectedUsername,
            'database_id' => $db->id,
        ]);
        $grantRes->assertStatus(302);
    }

    public function test_file_manager_lists_directory_and_blocks_path_traversal(): void
    {
        $client = User::where('username', 'client1')->first();

        // Safe listing
        $listRes = $this->actingAs($client)->getJson('/files/list?path=');
        $listRes->assertStatus(200);
        $listRes->assertJsonStructure(['status', 'current_path', 'items']);

        // Traversal attempt (../../etc)
        $traversalRes = $this->actingAs($client)->getJson('/files/list?path=../../etc');
        // Will sanitize or reject
        $this->assertStringNotContainsString('passwd', (string) $traversalRes->getContent());
    }

    public function test_file_manager_can_create_save_and_delete_file(): void
    {
        $client = User::where('username', 'client1')->first();

        // 1. Create file
        $createRes = $this->actingAs($client)->postJson('/files/create', [
            'path' => '',
            'name' => 'testfile.txt',
            'type' => 'file',
        ]);
        $createRes->assertJson(['status' => 'success']);

        // Ensure mock home file exists for SystemPath mustExist checks
        $mockFile = storage_path('app/homes/client1/testfile.txt');
        @mkdir(dirname($mockFile), 0755, true);
        file_put_contents($mockFile, 'Hello from LiteControl tests!');

        // 2. Save content
        $saveRes = $this->actingAs($client)->postJson('/files/save', [
            'path' => 'testfile.txt',
            'content' => 'Hello from LiteControl tests!',
        ]);
        $saveRes->assertJson(['status' => 'success']);

        // 3. Read content
        $this->mock(LcCliService::class, function ($mock): void {
            $mock->shouldReceive('run')->andReturn([
                'status' => 'success',
                'data' => ['content' => 'Hello from LiteControl tests!', 'size' => 29],
            ]);
        });
        $readRes = $this->actingAs($client)->getJson('/files/content?path=testfile.txt');
        $readRes->assertJson([
            'status' => 'success',
            'content' => 'Hello from LiteControl tests!',
        ]);

        // 4. Delete file
        $delRes = $this->actingAs($client)->postJson('/files/delete', [
            'path' => 'testfile.txt',
        ]);
        $delRes->assertJson(['status' => 'success']);
        @unlink($mockFile);
    }

    public function test_user_can_create_and_restore_backup(): void
    {
        $client = User::where('username', 'client1')->first();

        // View Backups
        $viewRes = $this->actingAs($client)->get('/backups');
        $viewRes->assertStatus(200);
        $viewRes->assertInertia(fn (Assert $page) => $page->component('Backup/Index'));

        // Trigger Backup
        $createRes = $this->actingAs($client)->post('/backups/create');
        $createRes->assertStatus(302);
        $this->assertDatabaseHas('backups', [
            'user_id' => $client->id,
            'type' => 'manual',
            'status' => 'active',
        ]);

        $backup = Backup::where('user_id', $client->id)->first();

        // Restore Backup
        $restoreRes = $this->actingAs($client)->post('/backups/restore', [
            'backup_path' => $backup->path,
        ]);
        $restoreRes->assertStatus(302);
    }

    public function test_user_can_configure_and_delete_backup_schedule(): void
    {
        $client = User::where('username', 'client1')->first();

        $scheduleRes = $this->actingAs($client)->post('/backups/schedules', [
            'frequency' => 'daily',
            'retention_count' => 7,
            'destination' => 'local',
        ]);

        $scheduleRes->assertStatus(302);
        $this->assertDatabaseHas('backup_schedules', [
            'user_id' => $client->id,
            'frequency' => 'daily',
            'retention_count' => 7,
        ]);

        $sched = BackupSchedule::where('user_id', $client->id)->first();

        $delRes = $this->actingAs($client)->delete("/backups/schedules/{$sched->id}");
        $delRes->assertStatus(302);
        $this->assertDatabaseMissing('backup_schedules', ['id' => $sched->id]);
    }

    public function test_index_scopes_live_db_map_to_authorized_databases_only(): void
    {
        $client = User::where('username', 'client1')->first();
        $ownedDb = DbModel::where('user_id', $client->id)->first();

        $driverMock = \Mockery::mock(\App\Domains\Database\Contracts\DatabaseDriverInterface::class);
        $driverMock->shouldReceive('listDatabases')->once()->andReturn([
            ['name' => $ownedDb->db_name, 'size_bytes' => 2048, 'size_human' => '2 KB', 'tables' => 3],
            ['name' => 'otheruser_secret', 'size_bytes' => 4096, 'size_human' => '4 KB', 'tables' => 9],
            ['name' => 'litecontrol', 'size_bytes' => 8192, 'size_human' => '8 KB', 'tables' => 25],
            ['name' => 'mysql', 'size_bytes' => 1024, 'size_human' => '1 KB', 'tables' => 10],
        ]);
        $this->app->instance(\App\Domains\Database\Contracts\DatabaseDriverInterface::class, $driverMock);

        $response = $this->actingAs($client)->get('/databases');
        $response->assertStatus(200);
        $response->assertInertia(fn (Assert $page) => $page
            ->component('Database/Index')
            ->has('liveDbMap', 1)
            ->has("liveDbMap.{$ownedDb->db_name}")
            ->missing('liveDbMap.otheruser_secret')
            ->missing('liveDbMap.litecontrol')
            ->missing('liveDbMap.mysql')
        );
    }

    public function test_phpmyadmin_sso_requires_post_and_admin_and_uses_cookie_not_query_token(): void
    {
        $admin = User::where('role', 'admin')->first();
        $client = User::where('username', 'client1')->first();

        // GET must be rejected with 405 Method Not Allowed
        $this->actingAs($admin)->get('/phpmyadmin/sso')->assertStatus(405);

        // Non-admin POST must be forbidden
        $this->actingAs($client)->post('/phpmyadmin/sso')->assertForbidden();

        // Admin POST sets HttpOnly cookie and redirects to /phpmyadmin/signon.php without query token
        $tmpDir = sys_get_temp_dir().'/lc_pma_test_'.uniqid();
        @mkdir($tmpDir, 0700, true);
        putenv("PMA_TMP_DIR={$tmpDir}");
        $_ENV['PMA_TMP_DIR'] = $tmpDir;
        $_SERVER['PMA_TMP_DIR'] = $tmpDir;

        try {
            $response = $this->actingAs($admin)->post('/phpmyadmin/sso');
            $response->assertRedirect('/phpmyadmin/signon.php');
            $response->assertCookie('lc_pma_sso_token');
            $this->assertStringNotContainsString('token=', (string) $response->headers->get('Location'));
        } finally {
            putenv('PMA_TMP_DIR');
            unset($_ENV['PMA_TMP_DIR'], $_SERVER['PMA_TMP_DIR']);
            array_map('unlink', glob("{$tmpDir}/*") ?: []);
            @rmdir($tmpDir);
        }
    }

    public function test_foreign_or_nonexistent_ids_do_not_leak_via_422_oracle(): void
    {
        $client = User::where('username', 'client1')->first();

        // Nonexistent domain_id should not return 422 exists error
        $resDomain = $this->actingAs($client)->post('/databases', [
            'db_name' => 'oracle_test_db',
            'domain_id' => 999999,
        ]);
        $resDomain->assertForbidden();

        // Nonexistent database_id in storeUser should return 403, not 422
        $resUser = $this->actingAs($client)->post('/databases/users', [
            'username' => 'oracleuser',
            'password' => 'StrongPass123!',
            'database_id' => 999999,
        ]);
        $resUser->assertForbidden();

        // Nonexistent database_id in grantPrivileges should return 403, not 422
        $resGrant = $this->actingAs($client)->post('/databases/grant', [
            'db_username' => 'nonexistent_user',
            'database_id' => 999999,
        ]);
        $resGrant->assertForbidden();
    }

    public function test_signon_template_enforces_atomic_token_consumption_and_session_regeneration(): void
    {
        $tpl = file_get_contents(base_path('../templates/phpmyadmin/signon.php.tpl'));
        $this->assertNotFalse($tpl);
        $this->assertStringContainsString('rename(', $tpl);
        $this->assertStringContainsString('session_regenerate_id(true)', $tpl);
        $this->assertStringContainsString('session.use_strict_mode', $tpl);
        $this->assertStringContainsString('lc_pma_sso_token', $tpl);
        $this->assertStringNotContainsString("\$_GET['token']", $tpl);
    }
}
