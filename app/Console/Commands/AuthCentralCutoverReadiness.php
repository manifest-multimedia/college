<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\AuthenticationService;
use App\Services\Authorization\AuthCentralIdentity;
use App\Services\Authorization\InstitutionalReconciliation;
use Illuminate\Console\Command;

final class AuthCentralCutoverReadiness extends Command
{
    protected $signature = 'authorization:cutover-readiness {--json : Emit aggregate JSON}';
    protected $description = 'Read-only AuthCentral cutover configuration and identity coverage check (not an activation command)';

    public function handle(AuthCentralIdentity $identity, InstitutionalReconciliation $reconciliation, AuthenticationService $auth): int
    {
        if ($auth->isRegular() && !config('authentication.authcentral.sso_signin_enabled')) {
            return $this->report(['status'=>'not_applicable', 'notice'=>'Regular authentication institution; no provider query performed.'], self::SUCCESS);
        }

        $checks = [];
        $checks['authcentral_method'] = $auth->isAuthCentral();
        $checks['general_sso_disabled_during_pilot'] = config('authentication.authcentral.sso_signin_enabled') === false;
        $checks['namespace_configured'] = false;
        try {
            $identity->issuer();
            $checks['namespace_configured'] = true;
        } catch (\DomainException) {}

        $login = $this->secureOrigin(config('authentication.authcentral.login_url'), '/login');
        $api = $this->secureOrigin(config('authentication.authcentral.api_url'), '/api/v1/college/sso-identity');
        $checks['secure_provider_login'] = $login !== null;
        $checks['secure_verified_identity_endpoint'] = $api !== null;
        $checks['same_provider_origin'] = $login !== null && $login === $api;
        $checks['secure_college_origin'] = $this->secureOrigin(config('app.url'), '') !== null;
        $ca = config('authentication.authcentral.ca_file');
        $checks['tls_verification_available'] = !$ca || (is_string($ca) && is_file($ca) && is_readable($ca));
        $checks['regular_login_visible_after_activation'] = (bool)config('branding.theme_settings.show_regular_login', true);
        $checks['registry_disabled_during_pilot'] = config('authentication.authcentral.registry_enabled') === false;
        $checks['password_sync_disabled_during_pilot'] = config('authentication.password_sync.enabled') === false;

        $coverage = null;
        $reviewers = null;
        if ($checks['authcentral_method'] && $checks['namespace_configured'] && $checks['secure_provider_login']
            && $checks['secure_verified_identity_endpoint'] && $checks['same_provider_origin']) {
            try {
                $reviewers = User::role('System')->count();
                $coverage = $reconciliation->inventory(true);
                $checks['two_system_accounts_for_independent_review'] = $reviewers >= 2;
                $checks['provider_inventory_available'] = $coverage['total_accounts'] > 0
                    && $coverage['identity_states']['provider_unavailable'] === 0;
            } catch (\Throwable) {
                // Do not emit queries, URLs, credentials or account information.
                $checks['provider_inventory_available'] = false;
            }
        } else {
            $checks['provider_inventory_available'] = false;
        }

        $unverified = $coverage === null ? null : $coverage['total_accounts'] - $coverage['identity_states']['verified'];
        $blocked = in_array(false, $checks, true) || $unverified !== 0;
        return $this->report([
            'status'=>$blocked ? 'blocked' : 'manual_acceptance_required',
            'checks'=>$checks,
            'system_accounts'=>$reviewers,
            'total_accounts'=>$coverage['total_accounts'] ?? null,
            'verified_provider_bindings'=>$coverage['identity_states']['verified'] ?? null,
            'other_accounts_requiring_scope_review'=>$unverified,
            'identity_states'=>$coverage['identity_states'] ?? null,
            'role_states'=>$coverage['role_states'] ?? null,
            'notice'=>'No accounts or settings changed. Unbound accounts may be intentionally regular-only; do not auto-link them. Even a passing report requires a reviewed SSO roster, local recovery tests, paired HTTPS acceptance (including canteen/credential flows where used), backups and an approved rollout window.',
        ], $blocked ? self::FAILURE : self::SUCCESS);
    }

    private function secureOrigin(mixed $url, string $path): ?string
    {
        $parts = is_string($url) ? parse_url($url) : false;
        if (!$parts || ($parts['scheme'] ?? null) !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || ($path === '' ? !in_array($parts['path'] ?? '', ['', '/'], true) : ($parts['path'] ?? '') !== $path)) {
            return null;
        }
        return strtolower($parts['host']).':'.($parts['port'] ?? 443);
    }

    private function report(array $result, int $exit): int
    {
        if ($this->option('json')) {
            $this->line(json_encode($result, JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
        } else {
            $this->info('Cutover status: '.$result['status']);
            if (isset($result['checks'])) {
                $this->table(['Check', 'Result'], collect($result['checks'])->map(fn ($ok, $name)=>[$name,$ok?'Pass':'Blocked'])->values()->all());
                $this->line('Accounts: '.($result['total_accounts'] ?? 'unknown').'; verified: '.($result['verified_provider_bindings'] ?? 'unknown').'; scope review: '.($result['other_accounts_requiring_scope_review'] ?? 'unknown'));
            }
            $this->line($result['notice']);
        }
        return $exit;
    }
}
