<?php

namespace App\Http\Controllers\Security;

use App\Domains\Identity\Services\TotpService;
use App\Domains\PanelConfig\Models\AuditLog;
use App\Domains\Security\Actions\AddFirewallRuleAction;
use App\Domains\Security\Actions\DeleteFirewallRuleAction;
use App\Domains\Security\Actions\UpdatePanelPortAction;
use App\Domains\Security\Actions\UpdatePanelSslAction;
use App\Domains\Security\Actions\UpdateSshPortAction;
use App\Domains\Security\Contracts\FirewallDriverInterface;
use App\Domains\Security\Models\FirewallRule;
use App\Domains\Security\ValueObjects\ImunifyStatus;
use App\Domains\ServerOps\Contracts\ModuleDriverInterface;
use App\Domains\Shared\ValueObjects\Port;
use App\Domains\WebServer\Actions\InstallCustomSslAction;
use App\Domains\WebServer\Actions\IssueSslAction;
use App\Domains\WebServer\Models\Domain;
use App\Exceptions\System\LcCliException;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class SecurityController extends Controller
{
    public function __construct(
        protected IssueSslAction $issueSsl,
        protected InstallCustomSslAction $installCustomSsl,
        protected FirewallDriverInterface $firewallDriver,
        protected ModuleDriverInterface $moduleCli
    ) {}

    /**
     * Domain SSL Certificates Manager.
     */
    public function ssl(Request $request): Response
    {
        $user = Auth::user();
        $domains = Domain::query()
            ->with('user:id,username')
            ->visibleTo($user)
            ->latest()
            ->get();

        return Inertia::render('Security/Ssl', [
            'domains' => $domains,
        ]);
    }

    /**
     * Issue Let's Encrypt SSL certificate for a domain.
     */
    public function issueSsl(Request $request)
    {
        $user = Auth::user();
        $validated = $request->validate([
            'domain_id' => ['required', 'exists:domains,id'],
        ]);

        $domain = Domain::findOrFail($validated['domain_id']);

        Gate::authorize('update', $domain);

        $res = $this->issueSsl->handle($domain, $user);

        if (($res['status'] ?? '') === 'error') {
            return redirect()->back()->with('error', $res['message'] ?? 'Failed to issue SSL certificate.');
        }

        return redirect()->back()->with('success', $res['message'] ?? 'SSL certificate issuance has been queued in the background.');
    }

    /**
     * Install Custom SSL certificate.
     */
    public function customSsl(Request $request)
    {
        $user = Auth::user();
        $validated = $request->validate([
            'domain_id' => ['required', 'exists:domains,id'],
            'certificate' => ['required', 'string'],
            'private_key' => ['required', 'string'],
        ]);

        $domain = Domain::findOrFail($validated['domain_id']);

        Gate::authorize('update', $domain);

        $res = $this->installCustomSsl->handle($domain, $validated['certificate'], $validated['private_key'], $user);

        if (($res['status'] ?? '') === 'error') {
            return redirect()->back()->with('error', $res['message'] ?? 'Failed to install custom SSL certificate.');
        }

        return redirect()->back()->with('success', $res['message'] ?? 'Custom SSL certificate installed.');
    }

    /**
     * Renew SSL certificate.
     */
    public function renewSsl(Request $request, Domain $domain)
    {
        Gate::authorize('update', $domain);

        $res = $this->issueSsl->handle($domain, $request->user(), true);

        if (($res['status'] ?? '') === 'error') {
            return redirect()->back()->with('error', $res['message'] ?? 'Failed to renew SSL certificate.');
        }

        return redirect()->back()->with('success', $res['message'] ?? 'SSL certificate renewed.');
    }

    /**
     * UFW Firewall Manager (Admin only).
     */
    public function ufw(): Response
    {
        $ufwData = $this->firewallDriver->getUfwStatus();
        $rules = $ufwData['rules'] ?? [];
        $active = $ufwData['active'] ?? true;

        if ($active && ! empty($rules)) {
            $this->syncDbRulesWithUfw($rules);
        }

        $dbRules = FirewallRule::latest()->get();

        return Inertia::render('Security/UfwFirewall', [
            'active' => $active,
            'systemRules' => $rules,
            'rules' => $dbRules,
        ]);
    }

    /**
     * Remove stale DB firewall rules that no longer exist in UFW.
     */
    protected function syncDbRulesWithUfw(array $ufwRules): void
    {
        FirewallRule::all()->each(function (FirewallRule $dbRule) use ($ufwRules) {
            $proto = ($dbRule->protocol && $dbRule->protocol !== 'any') ? $dbRule->protocol : 'tcp';
            $expectedTo = "{$dbRule->port}/{$proto}";
            $expectedAction = strtoupper($dbRule->action);

            $existsInUfw = collect($ufwRules)->contains(function (array $r) use ($dbRule, $expectedTo, $expectedAction) {
                $to = (string) ($r['to'] ?? '');
                $action = strtoupper((string) ($r['action'] ?? ''));

                $portMatches = $to === $expectedTo || $to === (string) $dbRule->port || str_starts_with($to, "{$expectedTo} ");
                $actionMatches = str_contains($action, $expectedAction);

                return $portMatches && $actionMatches;
            });

            if (! $existsInUfw) {
                $dbRule->delete();
            }
        });
    }

    /**
     * Add UFW Rule.
     */
    public function storeUfwRule(Request $request, AddFirewallRuleAction $action)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:50'],
            'port' => ['required', 'string', 'max:15'],
            'protocol' => ['required', 'in:tcp,udp,any'],
            'action' => ['required', 'in:allow,deny'],
            'source_ip' => ['nullable', 'string', 'max:45'],
        ]);

        try {
            $action->handle($validated, Auth::user(), $request->ip());

            return redirect()->back()->with('success', "Firewall rule created and applied: {$validated['action']} port {$validated['port']}.");
        } catch (LcCliException $e) {
            return redirect()->back()->with('error', $e->getMessage() ?: 'Failed to apply firewall rule.');
        }
    }

    /**
     * Delete UFW Rule.
     */
    public function deleteUfwRule(Request $request, $rule, DeleteFirewallRuleAction $action)
    {
        try {
            $action->handle($rule, Auth::user(), $request->ip());

            return redirect()->back()->with('success', 'Firewall rule removed successfully.');
        } catch (LcCliException $e) {
            return redirect()->back()->with('error', $e->getMessage() ?: 'Failed to remove firewall rule.');
        }
    }

    /**
     * Port Firewall Overview & Quick Toggle.
     */
    public function portFirewall(): Response
    {
        $ufwData = $this->firewallDriver->getUfwStatus();
        $rules = $ufwData['rules'] ?? [];

        $standardPorts = [
            ['name' => 'HTTP (Web)', 'port' => '80', 'protocol' => 'tcp', 'status' => 'open'],
            ['name' => 'HTTPS (SSL)', 'port' => '443', 'protocol' => 'tcp', 'status' => 'open'],
            ['name' => 'LiteControl Panel', 'port' => '8090', 'protocol' => 'tcp', 'status' => 'open'],
            ['name' => 'SSH Remote Access', 'port' => '22', 'protocol' => 'tcp', 'status' => 'open'],
            ['name' => 'MySQL Database', 'port' => '3306', 'protocol' => 'tcp', 'status' => 'restricted'],
            ['name' => 'FTP Transfer', 'port' => '21', 'protocol' => 'tcp', 'status' => 'closed'],
            ['name' => 'DNS Nameserver', 'port' => '53', 'protocol' => 'udp', 'status' => 'closed'],
            ['name' => 'SMTP Mail', 'port' => '25', 'protocol' => 'tcp', 'status' => 'closed'],
            ['name' => 'Secure SMTP (Submission)', 'port' => '587', 'protocol' => 'tcp', 'status' => 'closed'],
            ['name' => 'IMAPS Mail', 'port' => '993', 'protocol' => 'tcp', 'status' => 'closed'],
        ];

        return Inertia::render('Security/PortFirewall', [
            'standardPorts' => $standardPorts,
            'activeRules' => $rules,
        ]);
    }

    /**
     * Panel Port Settings.
     */
    public function panelPort(): Response
    {
        return Inertia::render('Security/PanelPort', [
            'currentPort' => 8090,
        ]);
    }

    /**
     * Update Panel Port.
     */
    public function updatePanelPort(Request $request, UpdatePanelPortAction $action)
    {
        $validated = $request->validate([
            'port' => ['required', 'integer', 'min:1024', 'max:65535'],
        ]);

        try {
            $action->handle(Port::fromInt((int) $validated['port']), Auth::user(), $request->ip());

            return redirect()->back()->with('success', "Panel listening port changed to {$validated['port']}.");
        } catch (LcCliException $e) {
            return redirect()->back()->with('error', $e->getMessage() ?: 'Failed to change panel port.');
        }
    }

    /**
     * SSH Port Settings.
     */
    public function sshPort(): Response
    {
        return Inertia::render('Security/SshPort', [
            'currentPort' => 22,
        ]);
    }

    /**
     * Update SSH Port.
     */
    public function updateSshPort(Request $request, UpdateSshPortAction $action)
    {
        $validated = $request->validate([
            'port' => ['required', 'integer', 'min:1', 'max:65535'],
        ]);

        try {
            $action->handle(Port::fromInt((int) $validated['port']), Auth::user(), $request->ip());

            return redirect()->back()->with('success', "SSH service port changed to {$validated['port']}.");
        } catch (LcCliException $e) {
            return redirect()->back()->with('error', $e->getMessage() ?: 'Failed to change SSH port.');
        }
    }

    /**
     * Panel SSL Certificate Manager.
     */
    public function panelSsl(): Response
    {
        $configuredDomain = is_readable('/etc/litecontrol/panel_domain')
            ? trim((string) file_get_contents('/etc/litecontrol/panel_domain'))
            : '';

        $panelPort = is_readable('/etc/litecontrol/port')
            ? (int) trim((string) file_get_contents('/etc/litecontrol/port'))
            : 8090;

        return Inertia::render('Security/PanelSsl', [
            'panelHost' => $configuredDomain !== '' ? $configuredDomain : request()->getHost(),
            'configuredDomain' => $configuredDomain !== '' ? $configuredDomain : null,
            'panelPort' => $panelPort > 0 ? $panelPort : 8090,
            'hasSsl' => true,
        ]);
    }

    /**
     * Update Panel SSL.
     */
    public function updatePanelSsl(Request $request, UpdatePanelSslAction $action)
    {
        $validated = $request->validate([
            'type' => ['required', 'in:letsencrypt,custom'],
            'domain' => ['required_if:type,letsencrypt', 'nullable', 'string', 'regex:/^[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}$/'],
            'certificate' => ['required_if:type,custom', 'nullable', 'string'],
            'private_key' => ['required_if:type,custom', 'nullable', 'string'],
        ]);

        try {
            $action->handle($validated, Auth::user(), $request->ip());

            $domain = ! empty($validated['domain']) ? strtolower(trim((string) $validated['domain'])) : null;
            $panelPort = is_readable('/etc/litecontrol/port')
                ? (int) trim((string) file_get_contents('/etc/litecontrol/port'))
                : 8090;
            $panelPort = $panelPort > 0 ? $panelPort : 8090;

            $message = $domain
                ? "LiteControl panel SSL updated. Access the panel at https://{$domain}:{$panelPort} and OLS WebAdmin at https://{$domain}:7080. Direct IP access has been disabled."
                : 'LiteControl panel SSL certificate updated successfully.';

            if ($domain) {
                $targetUrl = "https://{$domain}:{$panelPort}/security/panel-ssl";
                $request->session()->flash('success', $message);

                if ($request->header('X-Inertia')) {
                    return Inertia::location($targetUrl);
                }

                return redirect()->to($targetUrl)->with('success', $message);
            }

            return redirect()->back()->with('success', $message);
        } catch (LcCliException $e) {
            return redirect()->back()->with('error', $e->getMessage() ?: 'Failed to apply panel SSL certificate.');
        }
    }

    /**
     * Change Password View.
     */
    public function password(): Response
    {
        return Inertia::render('Security/Password');
    }

    /**
     * Update Password.
     */
    public function updatePassword(Request $request)
    {
        $user = Auth::user();

        $validated = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        $user->update([
            'password' => Hash::make($validated['password']),
        ]);

        AuditLog::create([
            'user_id' => $user->id,
            'action' => 'update_password',
            'command' => 'user.password',
            'status' => 'success',
            'ip_address' => $request->ip(),
        ]);

        return redirect()->back()->with('success', 'Your account password has been updated.');
    }

    /**
     * Two-Factor Authentication View.
     */
    public function twoFactor(Request $request, TotpService $totp): Response
    {
        $user = Auth::user();
        $enabled = $user->hasTwoFactorEnabled();

        $props = [
            'enabled' => $enabled,
            'recoveryCodes' => $request->session()->get('recoveryCodes'),
        ];

        if (! $enabled) {
            $secret = $request->session()->get('two_factor.pending_secret');
            if (! $secret) {
                $secret = $totp->generateSecret();
                $request->session()->put('two_factor.pending_secret', $secret);
            }

            $props['secret'] = $secret;
            $props['otpauthUri'] = $totp->getOtpAuthUri(
                config('app.name', 'LiteControl'),
                $user->email ?: $user->username,
                $secret
            );
        }

        return Inertia::render('Security/TwoFactor', $props);
    }

    /**
     * Confirm and enable Two-Factor Authentication.
     */
    public function confirmTwoFactor(Request $request, TotpService $totp, \App\Domains\Shared\Contracts\AuditLoggerInterface $auditLogger)
    {
        if ($request->session()->has('impersonator_id')) {
            abort(403, 'Two-factor authentication cannot be modified during impersonation.');
        }

        $request->validate([
            'current_password' => ['required', 'current_password'],
            'code' => ['required', 'string'],
        ]);

        $secret = $request->session()->get('two_factor.pending_secret');
        if (! $secret || ! $totp->verify($secret, $request->string('code')->toString())) {
            throw ValidationException::withMessages([
                'code' => __('The provided verification code is invalid. Please try again.'),
            ]);
        }

        $user = Auth::user();
        $recoveryCodes = $totp->generateRecoveryCodes();

        $user->update([
            'two_factor_secret' => Crypt::encryptString($secret),
            'two_factor_recovery_codes' => Crypt::encryptString(json_encode($recoveryCodes)),
            'two_factor_confirmed_at' => now(),
        ]);

        $request->session()->forget('two_factor.pending_secret');

        $auditLogger->log([
            'user_id' => $user->id,
            'action' => 'enable_2fa',
            'command' => 'auth.2fa.enable',
            'status' => 'success',
            'ip_address' => $request->ip(),
        ]);

        return back()
            ->with('success', 'Two-factor authentication enabled successfully.')
            ->with('recoveryCodes', $recoveryCodes);
    }

    /**
     * Toggle Two-Factor Authentication.
     */
    public function toggleTwoFactor(Request $request, \App\Domains\Shared\Contracts\AuditLoggerInterface $auditLogger)
    {
        if ($request->session()->has('impersonator_id')) {
            abort(403, 'Two-factor authentication cannot be modified during impersonation.');
        }

        $user = Auth::user();

        if ($user->two_factor_confirmed_at) {
            $request->validate([
                'current_password' => ['required', 'current_password'],
            ]);

            $user->update([
                'two_factor_secret' => null,
                'two_factor_recovery_codes' => null,
                'two_factor_confirmed_at' => null,
            ]);
            $msg = 'Two-factor authentication disabled.';
        } else {
            return redirect()->route('security.two-factor');
        }

        $auditLogger->log([
            'user_id' => $user->id,
            'action' => 'toggle_2fa',
            'command' => 'auth.2fa',
            'status' => 'success',
            'ip_address' => $request->ip(),
        ]);

        return redirect()->back()->with('success', $msg);
    }

    /**
     * ModSecurity View.
     */
    public function modSecurity(): Response
    {
        $data = $this->moduleCli->getModuleStatus('modsecurity');
        $status = $data['status'] ?? $data['state'] ?? 'not_installed';

        return Inertia::render('Security/ModSecurity', [
            'installed' => ! empty($data['installed']) && $status !== 'not_installed',
            'status' => $status,
            'cli_output' => $data,
        ]);
    }

    /**
     * ImunifyAV Antivirus View.
     */
    public function imunifyAv(): Response
    {
        $data = $this->moduleCli->getModuleStatus('imunifyav');
        $queueState = Cache::get('module_install_imunifyav');
        $error = Cache::get('module_install_imunifyav_error');
        $installLog = $this->moduleCli->getModuleInstallLog('imunifyav');

        $imunifyStatus = ImunifyStatus::fromCliData(
            cliData: $data,
            queueState: is_string($queueState) ? $queueState : null,
            installLog: $installLog !== '' ? $installLog : null,
            error: is_string($error) ? $error : null,
        );

        return Inertia::render('Security/ImunifyAv', [
            ...$imunifyStatus->toArray(),
            'cli_output' => $data,
        ]);
    }
}
