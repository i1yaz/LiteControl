<?php

namespace Tests\Unit;

use App\Support\Cli\LcCliService;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

class LcCliServiceTest extends TestCase
{
    public function test_mock_mode_returns_realistic_server_stats(): void
    {
        $service = new LcCliService('/usr/local/litecontrol/bin/lc-cli', true);

        $this->assertTrue($service->isMockMode());

        $response = $service->run('server', ['stats']);

        $this->assertEquals('success', $response['status']);
        $this->assertArrayHasKey('cpu_percent', $response['data']);
        $this->assertArrayHasKey('ram_percent', $response['data']);
        $this->assertArrayHasKey('disk_percent', $response['data']);
        $this->assertEquals('panel.local', $response['data']['hostname']);
    }

    public function test_mock_mode_returns_services_and_processes(): void
    {
        $service = new LcCliService('/usr/local/litecontrol/bin/lc-cli', true);

        $servicesResponse = $service->run('server', ['services']);
        $this->assertEquals('success', $servicesResponse['status']);
        $this->assertIsArray($servicesResponse['data']);
        $this->assertGreaterThanOrEqual(4, count($servicesResponse['data']));

        $processesResponse = $service->run('server', ['processes']);
        $this->assertEquals('success', $processesResponse['status']);
        $this->assertIsArray($processesResponse['data']);
    }

    public function test_real_execution_with_process_fake(): void
    {
        Process::fake([
            '*lc-cli*user*list*' => Process::result(
                output: json_encode([
                    'status' => 'success',
                    'message' => 'Users listed',
                    'data' => [
                        ['username' => 'testuser', 'uid' => 1001],
                    ],
                ]),
            ),
        ]);

        $service = new LcCliService('/usr/local/litecontrol/bin/lc-cli', false);
        $this->assertFalse($service->isMockMode());

        $response = $service->run('user', ['list']);

        $this->assertEquals('success', $response['status']);
        $this->assertEquals('Users listed', $response['message']);
        $this->assertEquals('testuser', $response['data'][0]['username']);
    }

    public function test_handles_process_failure_gracefully(): void
    {
        Process::fake([
            '*lc-cli*user*add*baduser*' => Process::result(
                output: 'User already exists',
                errorOutput: 'Invalid command arguments',
                exitCode: 1
            ),
        ]);

        $service = new LcCliService('/usr/local/litecontrol/bin/lc-cli', false);
        $response = $service->run('user', ['add', 'baduser', 'invalid']);

        $this->assertEquals('error', $response['status']);
        $this->assertStringContainsString('Invalid command arguments', $response['message']);
    }

    public function test_run_mail_routes_through_lc_cli_mail_without_silent_mock_fallback(): void
    {
        Process::fake([
            '*lc-cli*mail*install-core*--hostname=mail.example.com*' => Process::result(
                output: json_encode([
                    'status' => 'success',
                    'hostname' => 'mail.example.com',
                ]),
            ),
        ]);

        $service = new LcCliService('/usr/local/litecontrol/bin/lc-cli', false, '');
        $response = $service->runMail('install-core', ['--hostname=mail.example.com']);

        $this->assertEquals('success', $response['status']);
        $this->assertEquals('mail.example.com', $response['data']['hostname']);

        Process::assertRan(function ($process): bool {
            return $process->command === [
                'sudo',
                '/usr/local/litecontrol/bin/lc-cli',
                'mail',
                'install-core',
                '--hostname=mail.example.com',
            ];
        });
    }

    public function test_redact_args_masks_payload_flag_values(): void
    {
        $secretPayload = '{"api_key":"secret-key","webserver_password":"secret-pass"}';

        $separate = LcCliService::redactArgs('pdns', ['apply-config', '--payload', $secretPayload]);
        $this->assertSame(['apply-config', '--payload', '[REDACTED]'], $separate);

        $equals = LcCliService::redactArgs('pdns', ['apply-config', '--payload='.$secretPayload]);
        $this->assertSame(['apply-config', '--payload=[REDACTED]'], $equals);
    }
}
