<?php

declare(strict_types=1);

use App\Domains\ServerOps\Infrastructure\CliModuleAdapter;
use App\Domains\ServerOps\ModuleRegistry;
use App\Support\Cli\LcCliService;

it('maps every lc-cli module registry key and legacy alias to a module supported by scripts/ubuntu/commands/module.sh', function (): void {
    $scriptPath = dirname(__DIR__, 5).'/scripts/ubuntu/commands/module.sh';
    expect(is_file($scriptPath))->toBeTrue("Expected CLI module script at {$scriptPath}");

    $script = file_get_contents($scriptPath);
    expect($script)->toBeString();

    preg_match('/SUPPORTED_MODULES=\(([^)]+)\)/', $script, $matches);
    expect($matches)->toHaveKey(1);

    preg_match_all('/"([^"]+)"/', $matches[1], $modMatches);
    $supportedInBash = $modMatches[1];

    expect($supportedInBash)->toContain('ftp', 'dns', 'mail', 'mail_core', 'mail_filter', 'clamav', 'mail_webmail', 'modsecurity', 'imunifyav');

    foreach (array_merge(array_keys(ModuleRegistry::definitions()), ['powerdns']) as $key) {
        $normalized = ModuleRegistry::normalizeKey($key);
        expect($supportedInBash)->toContain($normalized);
    }
});

it('normalizes legacy powerdns key to dns when calling LcCliService', function (): void {
    $lcCli = Mockery::mock(LcCliService::class);
    $lcCli->shouldReceive('run')
        ->once()
        ->with('module', ['install', 'dns'])
        ->andReturn(['status' => 'success', 'data' => ['name' => 'dns', 'installed' => true]]);

    $lcCli->shouldReceive('run')
        ->once()
        ->with('module', ['status', 'dns'])
        ->andReturn(['status' => 'success', 'data' => ['name' => 'dns', 'installed' => true, 'status' => 'active']]);

    $lcCli->shouldReceive('run')
        ->once()
        ->with('module', ['remove', 'dns'])
        ->andReturn(['status' => 'success', 'data' => ['name' => 'dns', 'installed' => false]]);

    $adapter = new CliModuleAdapter($lcCli);

    expect($adapter->installModule('powerdns'))->toBe(['name' => 'dns', 'installed' => true]);
    expect($adapter->getModuleStatus('powerdns'))->toBe(['name' => 'dns', 'installed' => true, 'status' => 'active']);
    expect($adapter->removeModule('powerdns'))->toBe(['name' => 'dns', 'installed' => false]);
});

it('rejects invalid module names and symlinked log files in getModuleInstallLog', function (): void {
    $lcCli = Mockery::mock(LcCliService::class);
    $tmpDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'lc_mod_log_test_'.bin2hex(random_bytes(6));
    $outsideFile = sys_get_temp_dir().DIRECTORY_SEPARATOR.'lc_outside_secret_'.bin2hex(random_bytes(6)).'.txt';

    mkdir($tmpDir, 0755, true);
    file_put_contents($outsideFile, "SECRET-OUTSIDE-CONTENT\n");
    file_put_contents($tmpDir.DIRECTORY_SEPARATOR.'dns-install.log', "line1\nline2\nline3\n");

    try {
        $adapter = new CliModuleAdapter($lcCli, $tmpDir);

        // Rejects unknown / traversal module names even if a matching file exists
        file_put_contents($tmpDir.DIRECTORY_SEPARATOR.'evil-install.log', "should-not-read\n");
        expect($adapter->getModuleInstallLog('evil'))->toBe('');
        expect($adapter->getModuleInstallLog('../etc/passwd'))->toBe('');
        expect($adapter->getModuleInstallLog('unknown_mod'))->toBe('');

        // Reads valid regular module install log (including normalized legacy alias)
        expect($adapter->getModuleInstallLog('dns', 2))->toBe("line2\nline3");
        expect($adapter->getModuleInstallLog('powerdns', 2))->toBe("line2\nline3");

        // Rejects symlinked install log
        $symlinkPath = $tmpDir.DIRECTORY_SEPARATOR.'ftp-install.log';
        if (@symlink($outsideFile, $symlinkPath)) {
            expect($adapter->getModuleInstallLog('ftp'))->toBe('');
        }
    } finally {
        @unlink($tmpDir.DIRECTORY_SEPARATOR.'ftp-install.log');
        @unlink($tmpDir.DIRECTORY_SEPARATOR.'dns-install.log');
        @unlink($tmpDir.DIRECTORY_SEPARATOR.'evil-install.log');
        @rmdir($tmpDir);
        @unlink($outsideFile);
    }
});
