<?php

namespace App\Support\Cli;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;

class LcCliService
{
    protected string $cliPath;

    protected string $mailCliPath;

    protected bool $mockMode;

    public function __construct(?string $cliPath = null, ?bool $mockMode = null, ?string $mailCliPath = null)
    {
        $this->cliPath = $cliPath ?? env('LC_CLI_PATH', '/usr/local/litecontrol/bin/lc-cli');
        $this->mailCliPath = $mailCliPath ?? (string) env('LC_MAIL_CLI_PATH', '');
        // Force mock mode if explicit or if we are not running on Linux or CLI binary doesn't exist
        $this->mockMode = $mockMode ?? (
            (bool) env('LC_DEV_MOCK', false) ||
            PHP_OS_FAMILY === 'Windows' ||
            ! file_exists($this->cliPath)
        );
    }

    public function isMockMode(): bool
    {
        return $this->mockMode;
    }

    public static function redactArgs(string $command, array $args): array
    {
        $redacted = $args;
        $sub = isset($redacted[0]) ? (string) $redacted[0] : '';

        if (
            ($command === 'user' && $sub === 'add' && array_key_exists(2, $redacted))
            || ($command === 'db' && in_array($sub, ['create-user', 'password'], true) && array_key_exists(2, $redacted))
        ) {
            $redacted[2] = '[REDACTED]';
        }

        $count = count($redacted);
        for ($i = 0; $i < $count; $i++) {
            $val = (string) $redacted[$i];
            if (preg_match('/^(--(?:db-)?pass(?:word)?)=.+$/i', $val, $m)) {
                $redacted[$i] = $m[1].'=[REDACTED]';
            } elseif (preg_match('/^--(?:db-)?pass(?:word)?$/i', $val) && $i + 1 < $count) {
                $redacted[$i + 1] = '[REDACTED]';
                $i++;
            }
        }

        return $redacted;
    }

    /**
     * Execute an lc-cli command with arguments and return decoded JSON response.
     *
     * @param  string  $command  E.g. 'server', 'user', 'vhost', 'php', 'tuning', 'db', 'security', 'backup', 'module'
     * @param  array  $args  Arguments passed to the command
     * @param  string|null  $stdin  Optional stdin payload for secret delivery
     * @return array Standardized array: ['status' => 'success|error', 'message' => string, 'data' => mixed]
     */
    public function run(string $command, array $args = [], ?string $stdin = null): array
    {
        if ($this->mockMode) {
            return $this->mockResponse($command, $args);
        }

        try {
            $cmd = array_merge(['sudo', $this->cliPath, '--json', $command], $args);
            $timeout = ($command === 'module' && in_array($args[0] ?? '', ['install', 'remove'], true)) ? 1800 : 300;
            $process = Process::timeout($timeout);
            if ($stdin !== null) {
                $process = $process->input($stdin);
            }
            $result = $process->run($cmd);

            $output = trim($result->output());
            $decoded = json_decode($output, true);

            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                return $decoded;
            }

            // Fallback for non-JSON or command execution error
            return [
                'status' => $result->successful() ? 'success' : 'error',
                'message' => $result->successful()
                    ? 'Command executed successfully.'
                    : (trim($result->errorOutput()) ?: trim($result->output()) ?: 'Command failed with exit code '.$result->exitCode()),
                'data' => [
                    'raw_output' => $output,
                    'exit_code' => $result->exitCode(),
                ],
            ];
        } catch (\Throwable $e) {
            Log::error('LcCliService execution exception: '.$e->getMessage(), [
                'command' => $command,
                'args' => self::redactArgs($command, $args),
            ]);

            return [
                'status' => 'error',
                'message' => 'Exception executing lc-cli: '.$e->getMessage(),
                'data' => null,
            ];
        }
    }

    /**
     * Execute an lc-mail subcommand with flags and return standardized response.
     *
     * @param  string  $subcommand  E.g. 'install-core', 'uninstall-core', 'reconcile', 'evict-session', 'purge-mailbox', 'quota-usage'
     * @param  array<int, string>  $args  CLI flags passed to lc-mail
     * @return array{status: string, message: string, data: mixed}
     */
    public function runMail(string $subcommand, array $args = []): array
    {
        if ($this->mockMode) {
            return $this->mockMailResponse($subcommand, $args);
        }

        try {
            $cmd = ($this->mailCliPath !== '' && file_exists($this->mailCliPath))
                ? array_merge(['sudo', $this->mailCliPath, $subcommand], $args)
                : array_merge(['sudo', $this->cliPath, 'mail', $subcommand], $args);
            $timeout = in_array($subcommand, ['install-core', 'uninstall-core', 'filter-enable', 'webmail-install'], true) ? 1800 : 300;
            $result = Process::timeout($timeout)->run($cmd);

            $output = trim($result->output());
            $decoded = $output !== '' ? json_decode($output, true) : null;

            if (! $result->successful()) {
                return [
                    'status' => 'error',
                    'message' => trim($result->errorOutput()) ?: $output ?: "lc-mail {$subcommand} failed with exit code ".$result->exitCode(),
                    'data' => [
                        'raw_output' => $output,
                        'exit_code' => $result->exitCode(),
                    ],
                ];
            }

            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                return [
                    'status' => 'success',
                    'message' => "lc-mail {$subcommand} completed successfully.",
                    'data' => $decoded,
                ];
            }

            return [
                'status' => 'success',
                'message' => "lc-mail {$subcommand} completed successfully.",
                'data' => ['raw_output' => $output],
            ];
        } catch (\Throwable $e) {
            Log::error('LcCliService lc-mail execution exception: '.$e->getMessage(), [
                'subcommand' => $subcommand,
                'args' => self::redactArgs('mail', $args),
            ]);

            return [
                'status' => 'error',
                'message' => 'Exception executing lc-mail: '.$e->getMessage(),
                'data' => null,
            ];
        }
    }

    /**
     * Provide realistic mock JSON responses for lc-mail during local development and Windows testing.
     *
     * @param  array<int, string>  $args
     * @return array{status: string, message: string, data: array<string, mixed>}
     */
    protected function mockMailResponse(string $subcommand, array $args = []): array
    {
        return match ($subcommand) {
            'install-core' => [
                'status' => 'success',
                'message' => 'Mail core stack installed successfully.',
                'data' => ['installed' => true, 'driver' => 'postfix_dovecot', 'args' => $args],
            ],
            'uninstall-core' => [
                'status' => 'success',
                'message' => 'Mail core stack uninstalled successfully.',
                'data' => ['installed' => false, 'args' => $args],
            ],
            'reconcile' => [
                'status' => 'success',
                'message' => 'Mail server configuration reconciled.',
                'data' => ['reconciled' => true, 'reloaded' => []],
            ],
            'evict-session' => [
                'status' => 'success',
                'message' => 'Mail session evicted.',
                'data' => ['evicted' => true],
            ],
            'dkim-generate' => [
                'status' => 'success',
                'message' => 'DKIM key generated.',
                'data' => [
                    'public_key_txt' => 'v=DKIM1; k=rsa; p=MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEA',
                    'private_key_path' => '/var/lib/rspamd/dkim/mock.key',
                    'key_sha256' => hash('sha256', 'mock-dkim-key'),
                ],
            ],
            'dkim-remove' => [
                'status' => 'success',
                'message' => 'DKIM key removed.',
                'data' => ['removed' => true],
            ],
            'purge-mailbox', 'purge-domain' => [
                'status' => 'success',
                'message' => 'Mail data purged.',
                'data' => ['purged' => true],
            ],
            'quota-usage' => [
                'status' => 'success',
                'message' => 'Quota usage retrieved.',
                'data' => [],
            ],
            default => [
                'status' => 'success',
                'message' => "Mock lc-mail '{$subcommand}' completed successfully.",
                'data' => [],
            ],
        };
    }

    /**
     * Provide realistic mock JSON responses for local development and Windows testing.
     */
    protected function mockResponse(string $command, array $args = []): array
    {
        $sub = $args[0] ?? '';

        switch ($command) {
            case 'server':
                if ($sub === 'stats' || empty($sub)) {
                    return [
                        'status' => 'success',
                        'message' => 'Server statistics retrieved',
                        'data' => [
                            'cpu_percent' => 14.5,
                            'cpu_cores' => 4,
                            'load_avg' => [
                                '1m' => 0.42,
                                '5m' => 0.58,
                                '15m' => 0.35,
                            ],
                            'ram_total_mb' => 8192,
                            'ram_used_mb' => 2840,
                            'ram_percent' => 34.6,
                            'swap_total_mb' => 2048,
                            'swap_used_mb' => 128,
                            'disk_total_gb' => 100,
                            'disk_used_gb' => 22.4,
                            'disk_percent' => 22.4,
                            'hostname' => 'panel.local',
                            'server_ip' => '127.0.0.1',
                            'server_time' => now()->format('Y-m-d H:i:s T'),
                            'timezone' => 'UTC',
                            'uptime_human' => '14 days, 3 hours',
                            'uptime_seconds' => 1220400,
                            'os_pretty' => 'Ubuntu 24.04.1 LTS',
                            'ols_version' => 'OpenLiteSpeed 1.8.2',
                            'kernel' => '6.8.0-40-generic',
                        ],
                    ];
                }

                if ($sub === 'services') {
                    return [
                        'status' => 'success',
                        'message' => 'Service status retrieved',
                        'data' => [
                            ['name' => 'litecontrol-panel', 'service' => 'litecontrol-panel', 'status' => 'active', 'enabled' => true, 'description' => 'LiteControl Panel Web Server (Nginx)'],
                            ['name' => 'litecontrol-php', 'service' => 'litecontrol-php', 'status' => 'active', 'enabled' => true, 'description' => 'LiteControl Panel PHP-FPM Daemon'],
                            ['name' => 'litecontrol-worker', 'service' => 'litecontrol-worker', 'status' => 'active', 'enabled' => true, 'description' => 'LiteControl Panel Queue Worker'],
                            ['name' => 'openlitespeed', 'service' => 'lshttpd', 'status' => 'active', 'enabled' => true, 'description' => 'OpenLiteSpeed Web Server'],
                            ['name' => 'mariadb', 'service' => 'mariadb', 'status' => 'active', 'enabled' => true, 'description' => 'MariaDB SQL Database Server'],
                            ['name' => 'redis', 'service' => 'redis-server', 'status' => 'active', 'enabled' => true, 'description' => 'Redis In-Memory Cache & Queue'],
                            ['name' => 'ufw', 'service' => 'ufw', 'status' => 'active', 'enabled' => true, 'description' => 'Uncomplicated Firewall'],
                            ['name' => 'cron', 'service' => 'cron', 'status' => 'active', 'enabled' => true, 'description' => 'Cron Scheduled Tasks'],
                            ['name' => 'ssh', 'service' => 'ssh', 'status' => 'active', 'enabled' => true, 'description' => 'OpenSSH Remote Access'],
                        ],
                    ];
                }

                if ($sub === 'processes') {
                    return [
                        'status' => 'success',
                        'message' => 'Process list retrieved',
                        'data' => [
                            ['pid' => 1102, 'user' => 'nobody', 'cpu' => 1.2, 'mem' => 2.4, 'vsz' => '342M', 'rss' => '48M', 'stat' => 'S', 'time' => '00:04:12', 'command' => 'openlitespeed (lshttpd - #01)'],
                            ['pid' => 1150, 'user' => 'litecontrol', 'cpu' => 0.8, 'mem' => 1.8, 'vsz' => '210M', 'rss' => '36M', 'stat' => 'S', 'time' => '00:02:44', 'command' => 'lsphp (litecontrol_php)'],
                            ['pid' => 840, 'user' => 'mysql', 'cpu' => 0.5, 'mem' => 4.2, 'vsz' => '1.2G', 'rss' => '120M', 'stat' => 'Sl', 'time' => '00:15:30', 'command' => 'mariadbd'],
                            ['pid' => 910, 'user' => 'redis', 'cpu' => 0.1, 'mem' => 0.5, 'vsz' => '45M', 'rss' => '12M', 'stat' => 'Ssl', 'time' => '00:01:05', 'command' => 'redis-server 127.0.0.1:6379'],
                        ],
                    ];
                }

                if ($sub === 'timezone') {
                    $mode = $args[1] ?? 'get';
                    if ($mode === 'set') {
                        $tz = $args[2] ?? 'UTC';

                        return [
                            'status' => 'success',
                            'message' => "Timezone updated to '$tz'.",
                            'data' => ['timezone' => $tz],
                        ];
                    }

                    return [
                        'status' => 'success',
                        'message' => 'Current timezone.',
                        'data' => ['timezone' => 'UTC'],
                    ];
                }

                if ($sub === 'hostname') {
                    $mode = $args[1] ?? 'get';
                    if ($mode === 'set') {
                        $h = $args[2] ?? 'panel.local';

                        return [
                            'status' => 'success',
                            'message' => "Hostname updated to '$h'.",
                            'data' => ['hostname' => $h],
                        ];
                    }

                    return [
                        'status' => 'success',
                        'message' => 'Current hostname.',
                        'data' => ['hostname' => 'panel.local'],
                    ];
                }

                if ($sub === 'kill-process') {
                    $pid = (int) ($args[1] ?? 0);

                    return [
                        'status' => 'success',
                        'message' => "Process $pid terminated.",
                        'data' => ['pid' => $pid, 'terminated' => true],
                    ];
                }

                if ($sub === 'service-action') {
                    $svc = $args[1] ?? 'openlitespeed';
                    $act = $args[2] ?? 'restart';

                    return [
                        'status' => 'success',
                        'message' => "Executed '$act' on service '$svc'.",
                        'data' => ['service' => $svc, 'action' => $act, 'status' => 'active'],
                    ];
                }

                if ($sub === 'logs') {
                    $logType = $args[1] ?? 'ols-error';
                    $lines = (int) ($args[2] ?? 100);

                    return [
                        'status' => 'success',
                        'message' => 'Log entries retrieved.',
                        'data' => [
                            'log_type' => $logType,
                            'file' => "/usr/local/lsws/logs/{$logType}.log",
                            'lines' => $lines,
                            'content' => "[2026-11-06 00:00:01] [NOTICE] LiteControl system healthy.\n[2026-11-06 01:15:22] [INFO] Worker pool reloaded cleanly.\n[2026-11-06 03:00:00] [NOTICE] Daily log rotation executed.",
                        ],
                    ];
                }

                if ($sub === 'webadmin-status') {
                    $mockFile = sys_get_temp_dir().'/mock_enable_webadmin';
                    $enabled = file_exists($mockFile);
                    $ips = $enabled ? trim((string) @file_get_contents($mockFile)) : '';

                    return [
                        'status' => 'success',
                        'message' => 'WebAdmin status retrieved.',
                        'data' => [
                            'enabled' => $enabled,
                            'port' => 7080,
                            'allowed_ips' => $ips,
                            'enable_file' => '/usr/local/lsws/admin/conf/enable_webadmin',
                        ],
                    ];
                }

                if ($sub === 'webadmin-enable') {
                    $ips = $args[1] ?? '';
                    $mockFile = sys_get_temp_dir().'/mock_enable_webadmin';
                    @file_put_contents($mockFile, $ips);

                    return [
                        'status' => 'success',
                        'message' => 'OpenLiteSpeed WebAdmin console enabled on port 7080.',
                        'data' => [
                            'enabled' => true,
                            'port' => 7080,
                            'allowed_ips' => $ips,
                        ],
                    ];
                }

                if ($sub === 'webadmin-disable') {
                    $mockFile = sys_get_temp_dir().'/mock_enable_webadmin';
                    @unlink($mockFile);

                    return [
                        'status' => 'success',
                        'message' => 'OpenLiteSpeed WebAdmin console disabled.',
                        'data' => [
                            'enabled' => false,
                            'port' => 7080,
                            'allowed_ips' => '',
                        ],
                    ];
                }

                return ['status' => 'success', 'message' => "Mock server action '$sub' succeeded", 'data' => []];

            case 'user':
                if ($sub === 'list') {
                    return [
                        'status' => 'success',
                        'message' => 'User list retrieved',
                        'data' => [
                            ['username' => 'client1', 'uid' => 1001, 'gid' => 1001, 'home' => '/home/client1', 'disk_usage_bytes' => 104857600, 'disk_usage_human' => '100 MB', 'is_locked' => false],
                            ['username' => 'demouser', 'uid' => 1002, 'gid' => 1002, 'home' => '/home/demouser', 'disk_usage_bytes' => 52428800, 'disk_usage_human' => '50 MB', 'is_locked' => false],
                        ],
                    ];
                }

                return ['status' => 'success', 'message' => "User operation '$sub' completed", 'data' => []];

            case 'vhost':
                if ($sub === 'list') {
                    return [
                        'status' => 'success',
                        'message' => 'Virtual hosts retrieved',
                        'data' => [
                            ['domain' => 'client1.com', 'user' => 'client1', 'doc_root' => '/home/client1/client1.com/public_html', 'php_version' => '83', 'ssl' => true],
                            ['domain' => 'demouser.net', 'user' => 'demouser', 'doc_root' => '/home/demouser/demouser.net/public_html', 'php_version' => '82', 'ssl' => false],
                        ],
                    ];
                }
                if ($sub === 'suspend') {
                    $dom = $args[1] ?? 'example.com';

                    return [
                        'status' => 'success',
                        'message' => "VirtualHost '{$dom}' suspended.",
                        'data' => ['domain' => $dom, 'status' => 'suspended'],
                    ];
                }
                if ($sub === 'unsuspend') {
                    $dom = $args[1] ?? 'example.com';

                    return [
                        'status' => 'success',
                        'message' => "VirtualHost '{$dom}' unsuspended.",
                        'data' => ['domain' => $dom, 'status' => 'active'],
                    ];
                }
                if ($sub === 'alias-add') {
                    $dom = $args[1] ?? 'example.com';
                    $alias = $args[2] ?? 'alias.example.com';

                    return [
                        'status' => 'success',
                        'message' => "Domain alias '{$alias}' registered for '{$dom}'.",
                        'data' => ['domain' => $dom, 'alias' => $alias],
                    ];
                }
                if ($sub === 'conf-get') {
                    $dom = $args[1] ?? 'example.com';

                    return [
                        'status' => 'success',
                        'message' => "Configuration retrieved for '{$dom}'.",
                        'data' => [
                            'domain' => $dom,
                            'conf' => "docRoot                   /home/client1/{$dom}/public_html\nvhDomain                  {$dom}\nvhAliases                 www.{$dom}\nadminEmails               admin@{$dom}\nenableGzip                1\nenableBr                  1\n\ncontext / {\n  location                \$DOC_ROOT/\n  allowBrowse             1\n}\n",
                        ],
                    ];
                }
                if ($sub === 'conf-set') {
                    $dom = $args[1] ?? 'example.com';

                    return [
                        'status' => 'success',
                        'message' => "VirtualHost configuration for '{$dom}' validated and applied.",
                        'data' => [
                            'domain' => $dom,
                            'status' => 'saved',
                        ],
                    ];
                }
                if ($sub === 'size') {
                    $dom = $args[1] ?? 'example.com';

                    return [
                        'status' => 'success',
                        'message' => "Size calculated for '{$dom}'.",
                        'data' => ['domain' => $dom, 'size_bytes' => 5242880], // 5 MB
                    ];
                }

                return ['status' => 'success', 'message' => "Virtual host operation '$sub' completed", 'data' => []];

            case 'php':
                if ($sub === 'list') {
                    return [
                        'status' => 'success',
                        'message' => 'PHP versions list retrieved',
                        'data' => [
                            ['version' => '74', 'installed' => false, 'active' => false],
                            ['version' => '80', 'installed' => false, 'active' => false],
                            ['version' => '81', 'installed' => true, 'active' => true, 'path' => '/usr/local/lsws/lsphp81/bin/lsphp'],
                            ['version' => '82', 'installed' => true, 'active' => true, 'path' => '/usr/local/lsws/lsphp82/bin/lsphp'],
                            ['version' => '83', 'installed' => true, 'active' => true, 'is_default' => true, 'path' => '/usr/local/lsws/lsphp83/bin/lsphp'],
                            ['version' => '84', 'installed' => false, 'active' => false],
                            ['version' => '85', 'installed' => false, 'active' => false],
                        ],
                    ];
                }
                if ($sub === 'ini-get') {
                    $ver = $args[1] ?? '83';

                    return [
                        'status' => 'success',
                        'message' => "PHP $ver ini configuration retrieved",
                        'data' => [
                            'version' => $ver,
                            'ini_path' => "/usr/local/lsws/lsphp{$ver}/etc/php/{$ver}/litespeed/php.ini",
                            'directives' => [
                                'memory_limit' => '256M',
                                'upload_max_filesize' => '64M',
                                'post_max_size' => '64M',
                                'max_execution_time' => '300',
                                'max_input_vars' => '3000',
                                'display_errors' => 'Off',
                                'disable_functions' => 'exec,passthru,shell_exec,system,proc_open,popen',
                                'date.timezone' => 'UTC',
                            ],
                        ],
                    ];
                }

                if ($sub === 'ext-list') {
                    $ver = $args[1] ?? '83';

                    return [
                        'status' => 'success',
                        'message' => "PHP $ver extensions list retrieved",
                        'data' => [
                            'installed' => ['bcmath', 'curl', 'gd', 'imagick', 'intl', 'mbstring', 'mysql', 'opcache', 'pdo', 'redis', 'soap', 'xml', 'zip'],
                            'available' => ['memcached', 'mongodb', 'pgsql', 'sqlite3', 'xdebug', 'yaml'],
                        ],
                    ];
                }

                if ($sub === 'modules') {
                    $ver = $args[1] ?? '83';

                    return [
                        'status' => 'success',
                        'message' => "PHP $ver loaded modules",
                        'data' => [
                            'Core', 'date', 'libxml', 'openssl', 'pcre', 'zlib', 'filter', 'hash', 'json', 'pcntl', 'readline',
                            'Reflection', 'SPL', 'standard', 'bcmath', 'ctype', 'curl', 'dom', 'fileinfo', 'ftp', 'gd',
                            'iconv', 'intl', 'mbstring', 'mysqli', 'PDO', 'pdo_mysql', 'Phar', 'posix', 'redis', 'SimpleXML',
                            'soap', 'sockets', 'sodium', 'tokenizer', 'xml', 'xmlreader', 'xmlwriter', 'zip', 'Zend OPcache',
                        ],
                    ];
                }

                return ['status' => 'success', 'message' => "PHP operation '$sub' completed", 'data' => []];

            case 'db':
                if ($sub === 'list') {
                    return [
                        'status' => 'success',
                        'message' => 'Databases retrieved',
                        'data' => [
                            ['name' => 'client1_wp', 'size_bytes' => 12582912, 'size_human' => '12.0 MB', 'tables' => 14],
                            ['name' => 'client1_shop', 'size_bytes' => 33554432, 'size_human' => '32.0 MB', 'tables' => 28],
                        ],
                    ];
                }

                return ['status' => 'success', 'message' => "Database operation '$sub' completed", 'data' => ['db' => $args[1] ?? '']];

            case 'backup':
                if ($sub === 'list') {
                    return [
                        'status' => 'success',
                        'message' => 'Backups retrieved',
                        'data' => [
                            ['filename' => 'backup-client1-20261101_030000.tar.gz', 'path' => '/home/client1/backups/backup-client1-20261101_030000.tar.gz', 'size_bytes' => 45000000, 'size_human' => '42.9 MB', 'created_at' => '2026-11-01 03:00:00'],
                        ],
                    ];
                }
                if ($sub === 'create') {
                    $ts = now()->format('Ymd_His');
                    $user = $args[1] ?? 'client1';
                    $fn = "backup-{$user}-{$ts}.tar.gz";

                    return [
                        'status' => 'success',
                        'message' => "Backup archive created: $fn",
                        'data' => ['filename' => $fn, 'path' => "/home/{$user}/backups/{$fn}", 'size_bytes' => 52428800],
                    ];
                }

                return ['status' => 'success', 'message' => "Backup operation '$sub' completed", 'data' => []];

            case 'tuning':
                if ($sub === 'set') {
                    return [
                        'status' => 'success',
                        'message' => 'LiteSpeed tuning parameters updated successfully.',
                        'data' => [],
                    ];
                }

                return [
                    'status' => 'success',
                    'message' => 'Tuning configuration retrieved',
                    'data' => [
                        'maxConnections' => 10000,
                        'maxSSLConnections' => 8000,
                        'connTimeout' => 300,
                        'maxKeepAliveReq' => 1000,
                        'keepAliveTimeout' => 5,
                        'maxReqBodySize' => '500M',
                        'enableGzipCompress' => 1,
                        'gzipCompressLevel' => 6,
                        'quicEnable' => 1,
                    ],
                ];

            case 'module':
                if ($sub === 'install') {
                    $mod = $args[1] ?? '';

                    return [
                        'status' => 'success',
                        'message' => "Module '$mod' installed successfully.",
                        'data' => ['module' => $mod, 'installed' => true],
                    ];
                }
                if ($sub === 'remove') {
                    $mod = $args[1] ?? '';

                    return [
                        'status' => 'success',
                        'message' => "Module '$mod' removed successfully.",
                        'data' => ['module' => $mod, 'installed' => false],
                    ];
                }
                if ($sub === 'status') {
                    $mod = $args[1] ?? '';

                    return [
                        'status' => 'success',
                        'message' => "Module status for '$mod'.",
                        'data' => ['module' => $mod, 'state' => 'active', 'installed' => true],
                    ];
                }

                return [
                    'status' => 'success',
                    'message' => 'Module list retrieved',
                    'data' => [
                        ['name' => 'ftp', 'title' => 'Pure-FTPd', 'installed' => false, 'description' => 'FTP server with MySQL backend'],
                        ['name' => 'dns', 'title' => 'PowerDNS', 'installed' => false, 'description' => 'Authoritative DNS server with MySQL backend'],
                        ['name' => 'mail', 'title' => 'Postfix & Dovecot', 'installed' => false, 'description' => 'Full mail server with DKIM and Webmail support'],
                        ['name' => 'modsecurity', 'title' => 'ModSecurity + OWASP CRS', 'installed' => false, 'description' => 'Web Application Firewall for OpenLiteSpeed'],
                        ['name' => 'imunifyav', 'title' => 'ImunifyAV Antivirus', 'installed' => false, 'description' => 'Free malware and virus scanner for hosted files'],
                    ],
                ];

            case 'security':
                if ($sub === 'ufw-status') {
                    return [
                        'status' => 'success',
                        'message' => 'UFW status retrieved',
                        'data' => [
                            'status' => 'active',
                            'active' => true,
                            'rules' => [
                                ['id' => 1, 'number' => 1, 'to' => '22/tcp', 'action' => 'ALLOW IN', 'from' => 'Anywhere'],
                                ['id' => 2, 'number' => 2, 'to' => '80/tcp', 'action' => 'ALLOW IN', 'from' => 'Anywhere'],
                                ['id' => 3, 'number' => 3, 'to' => '443/tcp', 'action' => 'ALLOW IN', 'from' => 'Anywhere'],
                                ['id' => 4, 'number' => 4, 'to' => '8090/tcp', 'action' => 'ALLOW IN', 'from' => 'Anywhere'],
                            ],
                        ],
                    ];
                }
                if ($sub === 'ufw-allow') {
                    $port = $args[1] ?? '80';
                    $proto = $args[2] ?? 'tcp';
                    $src = $args[3] ?? 'Anywhere';

                    return [
                        'status' => 'success',
                        'message' => "Firewall rule added: ALLOW $port/$proto.",
                        'data' => ['port' => $port, 'proto' => $proto, 'action' => 'allow', 'source' => $src],
                    ];
                }
                if ($sub === 'ufw-deny') {
                    $port = $args[1] ?? '80';
                    $proto = $args[2] ?? 'tcp';
                    $src = $args[3] ?? 'Anywhere';

                    return [
                        'status' => 'success',
                        'message' => "Firewall rule added: DENY $port/$proto.",
                        'data' => ['port' => $port, 'proto' => $proto, 'action' => 'deny', 'source' => $src],
                    ];
                }
                if ($sub === 'ufw-delete') {
                    $spec = $args[1] ?? '';

                    return [
                        'status' => 'success',
                        'message' => "Firewall rule '$spec' deleted successfully.",
                        'data' => ['deleted' => $spec],
                    ];
                }
                if ($sub === 'panel-port') {
                    $newPort = (int) ($args[1] ?? 8090);

                    return [
                        'status' => 'success',
                        'message' => "Panel port changed successfully from 8090 to $newPort.",
                        'data' => ['old_port' => 8090, 'new_port' => $newPort],
                    ];
                }
                if ($sub === 'panel-ip-access') {
                    $mode = $args[1] ?? 'status';
                    $state = in_array($mode, ['disable', 'deny', 'off'], true) ? 'disabled' : 'enabled';

                    return [
                        'status' => 'success',
                        'message' => "Panel direct IP access is {$state} (port 8090).",
                        'data' => ['ip_access' => $state, 'panel_port' => 8090, 'panel_domain' => 'panel.local'],
                    ];
                }
                if ($sub === 'ssh-port') {
                    $newPort = (int) ($args[1] ?? 22);

                    return [
                        'status' => 'success',
                        'message' => "SSH port changed successfully from 22 to $newPort.",
                        'data' => ['old_port' => 22, 'new_port' => $newPort],
                    ];
                }

                return ['status' => 'success', 'message' => "Security operation '$sub' completed", 'data' => []];

            case 'ssl':
                if ($sub === 'issue') {
                    $dom = $args[1] ?? 'example.com';

                    return [
                        'status' => 'success',
                        'message' => "SSL certificate issued for $dom.",
                        'data' => ['domain' => $dom, 'ssl_enabled' => true, 'expires_at' => now()->addDays(90)->toIso8601String()],
                    ];
                }
                if ($sub === 'custom') {
                    $dom = $args[1] ?? 'example.com';

                    return [
                        'status' => 'success',
                        'message' => "Custom SSL certificate installed for $dom.",
                        'data' => ['domain' => $dom, 'ssl_enabled' => true, 'custom' => true],
                    ];
                }
                if ($sub === 'renew') {
                    $dom = $args[1] ?? 'example.com';

                    return [
                        'status' => 'success',
                        'message' => "SSL certificate renewed for $dom.",
                        'data' => ['domain' => $dom, 'ssl_enabled' => true, 'expires_at' => now()->addDays(90)->toIso8601String()],
                    ];
                }
                if ($sub === 'panel-ssl') {
                    return [
                        'status' => 'success',
                        'message' => 'Panel SSL certificate configured successfully.',
                        'data' => ['panel_ssl' => true],
                    ];
                }

                return ['status' => 'success', 'message' => "SSL operation '$sub' completed", 'data' => []];

            case 'filemanager':
                if ($sub === 'list') {
                    $baseDir = (string) ($args[1] ?? '');
                    $relPath = trim((string) ($args[2] ?? ''), '/');
                    $target = $relPath === ''
                        ? $baseDir
                        : rtrim($baseDir, '/\\').DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relPath);
                    $items = [];
                    if ($target !== '' && is_dir($target)) {
                        foreach (@scandir($target) ?: [] as $entry) {
                            if ($entry === '.' || $entry === '..') {
                                continue;
                            }
                            $full = rtrim($target, '/\\').DIRECTORY_SEPARATOR.$entry;
                            $isDir = is_dir($full);
                            $items[] = [
                                'name' => $entry,
                                'path' => $full,
                                'type' => $isDir ? 'dir' : 'file',
                                'size' => $isDir ? 0 : (int) (@filesize($full) ?: 0),
                                'permissions' => sprintf('%04o', (@fileperms($full) ?: 0644) & 0777),
                                'modified_at' => gmdate('c', @filemtime($full) ?: time()),
                            ];
                        }
                    }

                    return [
                        'status' => 'success',
                        'message' => 'Directory listed.',
                        'data' => $items,
                    ];
                }

                return ['status' => 'success', 'message' => "Mock operation '$command $sub' completed successfully.", 'data' => []];

            case 'pdns':
                if ($sub === 'status' || empty($sub)) {
                    return [
                        'status' => 'success',
                        'message' => 'PowerDNS status retrieved.',
                        'data' => [
                            'distro_family' => 'debian',
                            'config_path' => '/etc/powerdns/pdns.conf',
                            'drop_in_dir' => '/etc/powerdns/pdns.d',
                            'drop_in_path' => '/etc/powerdns/pdns.d/99-litecontrol.conf',
                            'service_name' => 'pdns',
                            'systemd_active' => true,
                            'systemd_state' => 'active',
                            'drop_in_present' => true,
                            'include_dir_enabled' => true,
                            'port_53' => [
                                'owner' => 'pdns_server',
                                'conflict' => false,
                                'listeners' => [
                                    ['protocol' => 'udp', 'local_ip' => '0.0.0.0', 'port' => 53, 'process' => 'pdns_server', 'pid' => 1290],
                                    ['protocol' => 'tcp', 'local_ip' => '0.0.0.0', 'port' => 53, 'process' => 'pdns_server', 'pid' => 1290],
                                ],
                            ],
                        ],
                    ];
                }

                if ($sub === 'apply-config') {
                    return [
                        'status' => 'success',
                        'message' => 'PowerDNS configuration validated and applied.',
                        'data' => [
                            'distro_family' => 'debian',
                            'config_path' => '/etc/powerdns/pdns.conf',
                            'drop_in_path' => '/etc/powerdns/pdns.d/99-litecontrol.conf',
                            'include_dir_updated' => false,
                            'validated' => true,
                            'service_state' => 'active',
                        ],
                    ];
                }

                return ['status' => 'success', 'message' => "Mock operation 'pdns $sub' completed successfully.", 'data' => []];

            case 'waf':
                if ($sub === 'detect' || empty($sub)) {
                    return [
                        'status' => 'success',
                        'message' => 'WAF engine detected.',
                        'data' => [
                            'engine' => 'openlitespeed',
                            'engine_version' => '1.8.2',
                            'waf_engine' => 'libmodsecurity3',
                            'module_installed' => true,
                            'crs_version' => '4.25.2',
                            'os_family' => 'debian',
                            'selinux_enforcing' => false,
                            'capabilities' => [
                                'supports_htaccess_override' => false,
                                'supports_json_audit_log' => false,
                                'supports_concurrent_audit_log' => true,
                                'supports_captcha_action' => false,
                            ],
                        ],
                    ];
                }

                if ($sub === 'logs') {
                    return [
                        'status' => 'success',
                        'message' => 'WAF audit hits retrieved.',
                        'data' => [
                            'hits' => [],
                            'count' => 0,
                        ],
                    ];
                }

                if (in_array($sub, ['apply-global', 'apply-domain', 'validate', 'remove-domain', 'install-verify'], true)) {
                    return [
                        'status' => 'success',
                        'message' => "WAF {$sub} completed.",
                        'data' => ['validated' => true],
                    ];
                }

                return ['status' => 'success', 'message' => "Mock operation 'waf $sub' completed successfully.", 'data' => []];

            default:
                return [
                    'status' => 'success',
                    'message' => "Mock operation '$command $sub' completed successfully.",
                    'data' => [],
                ];
        }
    }
}
