<?php

declare(strict_types=1);

use App\Domains\Deployment\Models\DomainDeploymentConfig;
use App\Http\Controllers\Api\DeploymentWebhookController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

test('DeploymentWebhookController::verifySignature fails closed when webhook secret is empty', function () {
    $controller = new DeploymentWebhookController();
    $method = new ReflectionMethod($controller, 'verifySignature');
    $method->setAccessible(true);

    $config = new DomainDeploymentConfig();
    $config->webhook_secret_encrypted = null;

    $request = Request::create('/api/webhooks/deploy/token', 'POST', [], [], [], [], '{}');

    expect($method->invoke($controller, $request, $config))->toBeFalse();
});

test('deploy webhook route has throttle middleware', function () {
    $route = Route::getRoutes()->getByName('api.webhooks.deploy');
    expect($route)->not->toBeNull();
    expect(implode(',', $route->gatherMiddleware()))->toContain('throttle:');
});
