<?php

use App\Domains\Identity\Models\User;
use App\Domains\Security\Actions\AddFirewallRuleAction;
use App\Domains\Security\Actions\DeleteFirewallRuleAction;
use App\Domains\Security\Contracts\FirewallDriverInterface;
use App\Domains\Security\Models\FirewallRule;
use App\Domains\Shared\Contracts\AuditLoggerInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(Tests\TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => 'admin', 'username' => 'adminuser']);
});

it('passes rule name as comment when adding a firewall rule', function () {
    $driver = Mockery::mock(FirewallDriverInterface::class);
    $driver->shouldReceive('addRule')
        ->once()
        ->with('allow', '8080', 'tcp', null, 'Temporary port for testing')
        ->andReturn(['status' => 'success']);

    $auditLogger = Mockery::mock(AuditLoggerInterface::class);
    $auditLogger->shouldReceive('log')->once();

    $action = new AddFirewallRuleAction($driver, $auditLogger);
    $rule = $action->handle([
        'name' => 'Temporary port for testing',
        'port' => '8080',
        'protocol' => 'tcp',
        'action' => 'allow',
        'source_ip' => null,
    ], $this->admin, '127.0.0.1');

    expect($rule->name)->toBe('Temporary port for testing');
    expect($rule->port)->toBe('8080');
});

it('deletes firewall rule in ufw using port/protocol spec instead of db id', function () {
    $dbRule = FirewallRule::create([
        'name' => 'Temporary port for testing',
        'port' => '8080',
        'protocol' => 'tcp',
        'action' => 'allow',
        'source_ip' => 'Anywhere',
    ]);

    $driver = Mockery::mock(FirewallDriverInterface::class);
    $driver->shouldReceive('deleteRule')
        ->once()
        ->with('8080/tcp')
        ->andReturn(['status' => 'success']);

    $auditLogger = Mockery::mock(AuditLoggerInterface::class);
    $auditLogger->shouldReceive('log')->once();

    $action = new DeleteFirewallRuleAction($driver, $auditLogger);
    $action->handle($dbRule->id, $this->admin, '127.0.0.1');

    expect(FirewallRule::find($dbRule->id))->toBeNull();
});

it('syncs and removes stale db firewall rules on ufw page refresh', function () {
    $activeRule = FirewallRule::create([
        'name' => 'SSH',
        'port' => '22',
        'protocol' => 'tcp',
        'action' => 'allow',
        'source_ip' => 'Anywhere',
    ]);

    $staleRule = FirewallRule::create([
        'name' => 'Temporary port for testing',
        'port' => '8080',
        'protocol' => 'tcp',
        'action' => 'allow',
        'source_ip' => 'Anywhere',
    ]);

    $driver = Mockery::mock(FirewallDriverInterface::class);
    $driver->shouldReceive('getUfwStatus')
        ->once()
        ->andReturn([
            'active' => true,
            'rules' => [
                ['to' => '22/tcp', 'action' => 'ALLOW IN', 'from' => 'Anywhere'],
            ],
        ]);
    $this->app->instance(FirewallDriverInterface::class, $driver);

    $this->actingAs($this->admin)
        ->get('/security/ufw')
        ->assertOk();

    expect(FirewallRule::find($activeRule->id))->not->toBeNull();
    expect(FirewallRule::find($staleRule->id))->toBeNull();
});

it('rejects arbitrary or unmanaged rule specs on DELETE /security/ufw/rules/{rule}', function (string $badRule) {
    $driver = Mockery::mock(FirewallDriverInterface::class);
    $driver->shouldNotReceive('deleteRule');
    $this->app->instance(FirewallDriverInterface::class, $driver);

    $this->actingAs($this->admin)
        ->delete('/security/ufw/rules/'.rawurlencode($badRule))
        ->assertNotFound();
})->with([
    'sed injection payload' => ['1|d;w /tmp/lc_poc_canary'],
    'raw port/proto spec' => ['80/tcp'],
    'non-existent numeric id' => ['99999'],
]);

it('deletes only managed FirewallRule records via DELETE /security/ufw/rules/{rule}', function () {
    $dbRule = FirewallRule::create([
        'name' => 'App Port',
        'port' => '8443',
        'protocol' => 'tcp',
        'action' => 'allow',
        'source_ip' => '10.0.0.5',
    ]);

    $driver = Mockery::mock(FirewallDriverInterface::class);
    $driver->shouldReceive('deleteRule')
        ->once()
        ->with('8443/tcp@10.0.0.5')
        ->andReturn(['status' => 'success']);
    $this->app->instance(FirewallDriverInterface::class, $driver);

    $this->actingAs($this->admin)
        ->delete("/security/ufw/rules/{$dbRule->id}")
        ->assertRedirect()
        ->assertSessionHas('success');

    expect(FirewallRule::find($dbRule->id))->toBeNull();
});

it('rejects invalid port, protocol, and source_ip on POST /security/ufw/rules with HTTP 422', function (array $payload, string $errorField) {
    $driver = Mockery::mock(FirewallDriverInterface::class);
    $driver->shouldNotReceive('addRule');
    $this->app->instance(FirewallDriverInterface::class, $driver);

    $this->actingAs($this->admin)
        ->postJson('/security/ufw/rules', array_merge([
            'name' => 'Test Rule',
            'port' => '8080',
            'protocol' => 'tcp',
            'action' => 'allow',
            'source_ip' => null,
        ], $payload))
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$errorField]);
})->with([
    'port with protocol suffix' => [['port' => '80/tcp'], 'port'],
    'port zero' => [['port' => 0], 'port'],
    'port out of range' => [['port' => 70000], 'port'],
    'port decimal' => [['port' => '80.5'], 'port'],
    'protocol any' => [['protocol' => 'any'], 'protocol'],
    'source_ip literal any' => [['source_ip' => 'any'], 'source_ip'],
    'source_ip invalid cidr prefix' => [['source_ip' => '1.2.3.4/99'], 'source_ip'],
    'source_ip hostname' => [['source_ip' => 'example.com'], 'source_ip'],
    'source_ip metacharacters' => [['source_ip' => '10.0.0.1;id'], 'source_ip'],
]);

it('accepts valid integer port and null or IP/CIDR source_ip on POST /security/ufw/rules', function (?string $sourceIp) {
    $driver = Mockery::mock(FirewallDriverInterface::class);
    $driver->shouldReceive('addRule')
        ->once()
        ->with('allow', '8080', 'tcp', $sourceIp, 'Valid Rule')
        ->andReturn(['status' => 'success']);
    $this->app->instance(FirewallDriverInterface::class, $driver);

    $this->actingAs($this->admin)
        ->post('/security/ufw/rules', [
            'name' => 'Valid Rule',
            'port' => 8080,
            'protocol' => 'tcp',
            'action' => 'allow',
            'source_ip' => $sourceIp,
        ])
        ->assertRedirect()
        ->assertSessionHas('success');
})->with([
    'null source_ip' => [null],
    'valid IPv4' => ['192.168.1.50'],
    'valid IPv4 CIDR' => ['10.0.0.0/24'],
    'valid IPv6' => ['2001:db8::1'],
    'valid IPv6 CIDR' => ['2001:db8::/32'],
]);
