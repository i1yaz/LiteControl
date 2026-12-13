<?php

declare(strict_types=1);

namespace Tests\Feature\Domains\PhpRuntime;

use App\Domains\Identity\Models\User;
use App\Domains\PhpRuntime\Actions\UpdatePhpIniAction;
use App\Domains\PhpRuntime\Contracts\PhpRuntimeDriverInterface;
use App\Domains\PhpRuntime\ValueObjects\PhpVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Mockery;
use Tests\TestCase;

class UpdatePhpIniSecurityTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'admin', 'username' => 'admin_ini_sec']);
        $this->user = User::factory()->create(['role' => 'user', 'username' => 'user_ini_sec']);
    }

    public function test_rejects_newline_and_crlf_injection_with_422_and_never_calls_driver(): void
    {
        $mock = Mockery::mock(PhpRuntimeDriverInterface::class);
        $mock->shouldNotReceive('setIni');
        $this->app->instance(PhpRuntimeDriverInterface::class, $mock);

        // Exact snapshot PoC canary from pass 08-phpruntime (LF)
        $this->actingAs($this->admin)
            ->postJson('/php/ini', [
                'version' => '83',
                'directives' => [
                    'memory_limit' => "256M\nauto_prepend_file=/tmp/lc_poc_canary",
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['directives.memory_limit']);

        // CRLF variant
        $this->actingAs($this->admin)
            ->postJson('/php/ini', [
                'version' => '83',
                'directives' => [
                    'memory_limit' => "256M\r\nauto_prepend_file=/tmp/lc_poc_canary",
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['directives.memory_limit']);

        // NUL byte variant
        $this->actingAs($this->admin)
            ->postJson('/php/ini', [
                'version' => '83',
                'directives' => [
                    'memory_limit' => "256M\0evil",
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['directives.memory_limit']);
    }

    public function test_rejects_pipe_and_backslash_injection_with_422_and_never_calls_driver(): void
    {
        $mock = Mockery::mock(PhpRuntimeDriverInterface::class);
        $mock->shouldNotReceive('setIni');
        $this->app->instance(PhpRuntimeDriverInterface::class, $mock);

        $this->actingAs($this->admin)
            ->postJson('/php/ini', [
                'version' => '83',
                'directives' => [
                    'memory_limit' => '256M|g',
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['directives.memory_limit']);

        $this->actingAs($this->admin)
            ->postJson('/php/ini', [
                'version' => '83',
                'directives' => [
                    'memory_limit' => '256M\\nfoo',
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['directives.memory_limit']);
    }

    public function test_rejects_disallowed_and_sensitive_directive_keys_with_422(): void
    {
        $mock = Mockery::mock(PhpRuntimeDriverInterface::class);
        $mock->shouldNotReceive('setIni');
        $this->app->instance(PhpRuntimeDriverInterface::class, $mock);

        $disallowedCases = [
            ['auto_prepend_file' => '/tmp/evil.php'],
            ['auto_append_file' => '/tmp/evil.php'],
            ['extension' => 'evil.so'],
            ['zend_extension' => 'evil.so'],
            ['open_basedir' => '/'],
            ['disable_functions' => ''],
            ['sendmail_path' => '/bin/sh'],
            ['unknown_key' => '1'],
        ];

        foreach ($disallowedCases as $directives) {
            $key = array_key_first($directives);
            $this->actingAs($this->admin)
                ->postJson('/php/ini', [
                    'version' => '83',
                    'directives' => $directives,
                ])
                ->assertStatus(422)
                ->assertJsonValidationErrors(["directives.{$key}"]);
        }
    }

    public function test_accepts_valid_allowlisted_directives_and_invokes_driver_cleanly(): void
    {
        $expected = [
            'memory_limit' => '256M',
            'upload_max_filesize' => '64M',
            'max_execution_time' => '60',
            'display_errors' => 'Off',
            'date.timezone' => 'UTC',
        ];

        $mock = Mockery::mock(PhpRuntimeDriverInterface::class);
        foreach ($expected as $k => $v) {
            $mock->shouldReceive('setIni')
                ->once()
                ->withArgs(fn (PhpVersion $ver, string $key, string $val) => $ver->value === '83' && $key === $k && $val === $v)
                ->andReturn(['version' => '83', 'directive' => $k, 'value' => $v]);
        }
        $this->app->instance(PhpRuntimeDriverInterface::class, $mock);

        $this->actingAs($this->admin)
            ->post('/php/ini', [
                'version' => '83',
                'directives' => $expected,
            ])
            ->assertRedirect()
            ->assertSessionHas('success');
    }

    public function test_action_enforces_allowlist_and_character_guards_fail_fast(): void
    {
        $mock = Mockery::mock(PhpRuntimeDriverInterface::class);
        $mock->shouldNotReceive('setIni');

        $action = new UpdatePhpIniAction($mock);

        try {
            $action->handle(
                new PhpVersion('83'),
                [
                    'memory_limit' => '256M',
                    'auto_prepend_file' => '/tmp/evil.php',
                ],
                $this->admin,
                '127.0.0.1'
            );
            $this->fail('Expected InvalidArgumentException for disallowed directive key.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('auto_prepend_file', $e->getMessage());
        }

        try {
            $action->handle(
                new PhpVersion('83'),
                [
                    'memory_limit' => "256M\nauto_prepend_file=/tmp/lc_poc_canary",
                ],
                $this->admin,
                '127.0.0.1'
            );
            $this->fail('Expected InvalidArgumentException for newline injection.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('forbidden', $e->getMessage());
        }
    }

    public function test_non_admin_cannot_update_php_ini(): void
    {
        $mock = Mockery::mock(PhpRuntimeDriverInterface::class);
        $mock->shouldNotReceive('setIni');
        $this->app->instance(PhpRuntimeDriverInterface::class, $mock);

        $this->actingAs($this->user)
            ->postJson('/php/ini', [
                'version' => '83',
                'directives' => ['memory_limit' => '256M'],
            ])
            ->assertForbidden();
    }
}
