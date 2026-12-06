<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domains\Deployment\Jobs\RunAtomicDeploymentJob;
use App\Domains\Deployment\Models\DomainDeployment;
use App\Domains\Deployment\Models\DomainDeploymentConfig;
use App\Domains\HostingPlans\Enums\PanelFeature;
use App\Domains\HostingPlans\Services\FeatureGate;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class DeploymentWebhookController extends Controller
{
    public function __invoke(Request $request, string $webhook_token): JsonResponse
    {
        $config = DomainDeploymentConfig::with('domain.user')
            ->where('webhook_token', $webhook_token)
            ->first();

        if (! $config || $config->mode !== 'atomic') {
            return response()->json(['error' => 'Webhook not found or atomic mode disabled.'], 404);
        }

        if (! $this->verifySignature($request, $config)) {
            return response()->json(['error' => 'Invalid webhook signature.'], 403);
        }

        $owner = $config->domain?->user;
        if (! $owner || ! $owner->isActive()) {
            Log::warning('Blocked deployment webhook for inactive owner.', [
                'domain_id' => $config->domain_id,
                'owner_id' => $owner?->id,
                'owner_status' => $owner?->status,
            ]);

            return response()->json(['error' => 'Account is suspended.'], 403);
        }

        if (! app(FeatureGate::class)->allows($owner, PanelFeature::AtomicDeployment)) {
            Log::warning('Blocked deployment webhook: atomic deployment feature disabled on owner package.', [
                'domain_id' => $config->domain_id,
                'owner_id' => $owner->id,
                'package_id' => $owner->package_id,
            ]);

            return response()->json(['error' => 'Atomic deployment feature is not enabled for this account.'], 403);
        }

        $ref = trim((string) $request->input('ref', ''));
        $pushedBranch = str_starts_with($ref, 'refs/heads/')
            ? substr($ref, strlen('refs/heads/'))
            : $ref;

        if ($pushedBranch === '' || $pushedBranch !== $config->branch) {
            return response()->json(['skipped' => 'branch_mismatch'], 202);
        }

        $hasActiveDeployment = DomainDeployment::query()
            ->where('domain_id', $config->domain_id)
            ->whereIn('status', ['queued', 'running'])
            ->exists();

        if ($hasActiveDeployment) {
            return response()->json(['skipped' => 'deployment_in_progress'], 202);
        }

        $deployment = DomainDeployment::create([
            'domain_id' => $config->domain_id,
            'release_id' => now()->format('Ymd_His'),
            'branch' => $config->branch,
            'trigger_type' => 'webhook',
            'status' => 'queued',
        ]);

        RunAtomicDeploymentJob::dispatch($config, $deployment);

        return response()->json([
            'status' => 'queued',
            'release_id' => $deployment->release_id,
        ], 202);
    }

    private function verifySignature(Request $request, DomainDeploymentConfig $config): bool
    {
        if (! $config->webhook_secret_encrypted) {
            return false;
        }

        $secret = (string) $config->webhook_secret_encrypted;
        $rawBody = $request->getContent();

        if ($signature = $request->header('X-Hub-Signature-256')) {
            $expected = 'sha256='.hash_hmac('sha256', $rawBody, $secret);

            return hash_equals($expected, $signature);
        }

        if ($gitlabToken = $request->header('X-Gitlab-Token')) {
            return hash_equals($secret, $gitlabToken);
        }

        if ($bitbucketSig = $request->header('X-Hub-Signature')) {
            $expected = 'sha1='.hash_hmac('sha1', $rawBody, $secret);

            return hash_equals($expected, $bitbucketSig);
        }

        return false;
    }
}
