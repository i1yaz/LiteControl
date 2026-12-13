<?php

namespace Tests\Feature;

use App\Domains\HostingPlans\Models\Package;
use App\Domains\Identity\Models\User;
use App\Domains\WebServer\Models\Domain;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class WebServerSecurityRegressionTest extends TestCase
{
    use RefreshDatabase;

    protected Package $package;

    protected User $admin;

    protected User $reseller;

    protected User $client;

    protected Domain $domain;

    protected function setUp(): void
    {
        parent::setUp();

        $this->package = Package::create([
            'name' => 'Starter',
            'disk_quota_mb' => 1000,
            'bandwidth_mb' => 10000,
            'max_domains' => 10,
            'max_subdomains' => 10,
            'max_databases' => 5,
            'max_ftp_accounts' => 5,
            'max_email_accounts' => 5,
        ]);

        $this->admin = User::create([
            'name' => 'Admin User',
            'username' => 'admin',
            'email' => 'admin@test.local',
            'password' => 'secret123',
            'role' => 'admin',
            'package_id' => $this->package->id,
            'status' => 'active',
        ]);

        $this->reseller = User::create([
            'name' => 'Reseller User',
            'username' => 'reseller1',
            'email' => 'reseller1@test.local',
            'password' => 'secret123',
            'role' => 'reseller',
            'package_id' => $this->package->id,
            'status' => 'active',
        ]);

        $this->client = User::create([
            'name' => 'Client One',
            'username' => 'client1',
            'email' => 'client1@test.local',
            'password' => 'secret123',
            'role' => 'user',
            'reseller_id' => $this->reseller->id,
            'package_id' => $this->package->id,
            'status' => 'active',
        ]);

        $this->domain = Domain::forceCreate([
            'user_id' => $this->client->id,
            'domain' => 'example.test',
            'type' => 'primary',
            'document_root' => '/home/client1/example.test/public_html',
            'php_version' => '83',
            'ssl_enabled' => false,
            'status' => 'active',
        ]);
    }

    // -------------------------------------------------------------------------
    // Finding 1: Raw vhost-conf restricted strictly to Admin
    // -------------------------------------------------------------------------

    public function test_regular_user_cannot_save_or_view_raw_vhost_conf(): void
    {
        $payload = [
            'conf' => "docRoot /\nvhDomain example.test\n",
        ];

        $this->actingAs($this->client)
            ->postJson("/domains/{$this->domain->id}/vhost-conf", $payload)
            ->assertStatus(403);

        $this->actingAs($this->client)
            ->getJson("/domains/{$this->domain->id}/vhost-conf")
            ->assertStatus(403);
    }

    public function test_reseller_cannot_save_or_view_raw_vhost_conf(): void
    {
        $payload = [
            'conf' => "docRoot /\nvhDomain example.test\n",
        ];

        $this->actingAs($this->reseller)
            ->postJson("/domains/{$this->domain->id}/vhost-conf", $payload)
            ->assertStatus(403);

        $this->actingAs($this->reseller)
            ->getJson("/domains/{$this->domain->id}/vhost-conf")
            ->assertStatus(403);
    }

    public function test_admin_can_view_and_save_raw_vhost_conf(): void
    {
        $this->actingAs($this->admin)
            ->getJson("/domains/{$this->domain->id}/vhost-conf")
            ->assertStatus(200)
            ->assertJsonStructure(['status', 'domain', 'conf']);

        $this->actingAs($this->admin)
            ->postJson("/domains/{$this->domain->id}/vhost-conf", [
                'conf' => "docRoot /home/client1/example.test/public_html\nvhDomain example.test\n",
            ])
            ->assertStatus(200)
            ->assertJson(['status' => 'success']);
    }

    // -------------------------------------------------------------------------
    // Findings 2 & 3: Strict positive validation on public_path
    // -------------------------------------------------------------------------

    /**
     * @return array<string, array{0: string}>
     */
    public static function invalidPublicPathProvider(): array
    {
        return [
            'newline injection' => ["foo\ndocRoot /"],
            'carriage return' => ["foo\rbar"],
            'embedded crlf' => ["public\r\nbar"],
            'parent traversal' => ['../'],
            'deep traversal' => ['../../etc'],
            'nested traversal' => ['public/../../etc'],
            'dot segment' => ['./public'],
            'pipe metachar' => ['public|id'],
            'leading slash' => ['/etc/passwd'],
            'backslash' => ['public\\secret'],
            'semicolon' => ['public;id'],
            'ampersand' => ['public&id'],
            'dollar' => ['public$HOME'],
            'backtick' => ['public`id`'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidPublicPathProvider')]
    public function test_store_domain_rejects_invalid_public_path_with_422(string $badPath): void
    {
        $response = $this->actingAs($this->client)->postJson('/domains', [
            'domain' => 'poc-store.test',
            'php_version' => '83',
            'public_path' => $badPath,
            'ssl_enabled' => false,
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['public_path']);
        $this->assertDatabaseMissing('domains', ['domain' => 'poc-store.test']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidPublicPathProvider')]
    public function test_update_domain_rejects_invalid_public_path_with_422(string $badPath): void
    {
        $response = $this->actingAs($this->client)->putJson("/domains/{$this->domain->id}", [
            'php_version' => '83',
            'public_path' => $badPath,
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['public_path']);
        $this->assertEquals('/home/client1/example.test/public_html', $this->domain->fresh()->document_root);
    }

    public function test_public_path_value_object_rejects_bare_control_characters(): void
    {
        foreach (["\n", "\r", "\0", "\t", "foo\nbar", "foo\rbar", '/leading', '../up', 'a|b'] as $invalid) {
            try {
                \App\Domains\WebServer\ValueObjects\PublicPath::fromNullable($invalid);
                $this->fail('Expected InvalidArgumentException for: '.json_encode($invalid));
            } catch (\InvalidArgumentException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }
    }

    public function test_store_and_update_domain_accept_valid_nested_public_paths(): void
    {
        $createRes = $this->actingAs($this->client)->post('/domains', [
            'domain' => 'validnested.test',
            'php_version' => '83',
            'public_path' => 'app/public',
            'ssl_enabled' => false,
        ]);

        $createRes->assertRedirect('/domains');
        $created = Domain::where('domain', 'validnested.test')->firstOrFail();
        $this->assertEquals('app/public', $created->public_path);
        $this->assertEquals('/home/client1/validnested.test/public_html/app/public', $created->document_root);

        $updateRes = $this->actingAs($this->client)->put("/domains/{$created->id}", [
            'php_version' => '83',
            'public_path' => 'public',
        ]);

        $updateRes->assertRedirect();
        $this->assertEquals('public', $created->fresh()->public_path);
        $this->assertEquals('/home/client1/validnested.test/public_html/public', $created->fresh()->document_root);
    }

    // -------------------------------------------------------------------------
    // Finding 3: Confine .htaccess read/write to tenant domain root
    // -------------------------------------------------------------------------

    public function test_htaccess_blocks_legacy_traversal_document_root(): void
    {
        $this->domain->forceFill([
            'document_root' => '/home/client1/example.test/public_html/../../etc',
        ])->save();

        $this->actingAs($this->client)
            ->getJson("/domains/{$this->domain->id}/htaccess")
            ->assertStatus(422);

        $this->actingAs($this->client)
            ->postJson("/domains/{$this->domain->id}/htaccess", [
                'content' => 'RewriteEngine On',
            ])
            ->assertStatus(422);
    }

    public function test_htaccess_blocks_document_root_outside_tenant_domain_dir(): void
    {
        $this->domain->forceFill([
            'document_root' => '/etc',
        ])->save();

        $this->actingAs($this->client)
            ->getJson("/domains/{$this->domain->id}/htaccess")
            ->assertStatus(422);

        $this->actingAs($this->client)
            ->postJson("/domains/{$this->domain->id}/htaccess", [
                'content' => 'RewriteEngine On',
            ])
            ->assertStatus(422);
    }

    public function test_htaccess_blocks_symlinked_htaccess_target_outside_tenant_root(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('POSIX symlink boundary test requires Linux/macOS.');
        }

        $sandbox = sys_get_temp_dir().'/lc_htaccess_sec_'.uniqid();
        $outsideFile = $sandbox.'/outside_secret.txt';
        $tenantDocRoot = $sandbox.'/home/client1/example.test/public_html';

        File::makeDirectory($tenantDocRoot, 0755, true);
        file_put_contents($outsideFile, 'SECRET_DATA');
        symlink($outsideFile, $tenantDocRoot.'/.htaccess');

        try {
            $this->domain->forceFill([
                'document_root' => $tenantDocRoot,
            ])->save();

            // Even if base dir matched, symlinked .htaccess must be rejected
            $this->actingAs($this->client)
                ->getJson("/domains/{$this->domain->id}/htaccess")
                ->assertStatus(422);

            $this->actingAs($this->client)
                ->postJson("/domains/{$this->domain->id}/htaccess", [
                    'content' => 'OVERWRITTEN',
                ])
                ->assertStatus(422);

            $this->assertEquals('SECRET_DATA', file_get_contents($outsideFile));
        } finally {
            File::deleteDirectory($sandbox);
        }
    }
}
