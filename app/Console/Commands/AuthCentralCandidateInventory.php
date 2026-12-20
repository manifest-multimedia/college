<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Identify the *size* of the manual verification workload before an issuer is
 * configured. An email match is never authorization to link two accounts.
 */
final class AuthCentralCandidateInventory extends Command
{
    protected $signature = 'authorization:identity-candidates {--json : Aggregate results only; never print accounts}';

    protected $description = 'Read-only cross-system email candidate counts for institutional SSO review';

    public function handle(): int
    {
        if (config('authentication.method') !== 'authcentral') {
            return $this->report([
                'status' => 'not_applicable',
                'notice' => 'The institution does not use AuthCentral authentication.',
            ], self::SUCCESS);
        }

        try {
            // Bound the read before materializing either account collection.
            $localCount = DB::table('users')->count();
            $providerCount = DB::connection('authcentral')->table('users')->count();
            if ($localCount > 50000 || $providerCount > 50000) {
                return $this->report([
                    'status' => 'blocked',
                    'notice' => 'Account inventory exceeds the safe aggregate analysis limit.',
                ], self::FAILURE);
            }

            $local = DB::table('users')->get(['email', 'authcentral_user_id', 'authcentral_issuer']);
            $provider = DB::connection('authcentral')->table('users')
                ->get(['email', 'status', 'email_verified_at']);

            $normalize = static fn ($email): ?string =>
                is_string($email) && trim($email) !== '' ? strtolower(trim($email)) : null;

            $localCounts = $local->map(fn ($row) => $normalize($row->email))
                ->filter()->countBy();
            $providerByEmail = $provider->groupBy(fn ($row) => $normalize($row->email) ?? '');

            $matched = $review = $unmatched = $bound = $partial = 0;
            foreach ($local as $user) {
                if ($user->authcentral_user_id !== null && $user->authcentral_issuer !== null) {
                    $bound++;
                } elseif (($user->authcentral_user_id === null) !== ($user->authcentral_issuer === null)) {
                    $partial++;
                }

                $email = $normalize($user->email);
                $matches = $email === null ? collect() : $providerByEmail->get($email, collect());
                if ($matches->isEmpty()) {
                    $unmatched++;
                } elseif ($matches->count() === 1 && $localCounts->get($email) === 1
                    && $matches->first()->status === 'active'
                    && $matches->first()->email_verified_at !== null) {
                    $matched++;
                } else {
                    $review++;
                }
            }

            return $this->report([
                'status' => 'manual_review_required',
                'generated_at' => now()->toIso8601String(),
                'local_accounts' => $local->count(),
                'provider_accounts' => $provider->count(),
                'unique_active_verified_email_candidates' => $matched,
                'other_email_matches_needing_review' => $review,
                'no_matching_provider_email' => $unmatched,
                'accounts_with_two_binding_fields' => $bound,
                'accounts_with_partial_binding' => $partial,
                'notice' => 'Point-in-time aggregate candidate-only inventory, not a cross-database transaction snapshot. Matching emails are not identity proof. No records were linked, altered, exported or approved; independently verify both accounts before binding.',
            ], self::SUCCESS);
        } catch (\Throwable) {
            return $this->report([
                'status' => 'blocked',
                'notice' => 'Provider data is unavailable or incompatible. No identities were classified or changed.',
            ], self::FAILURE);
        }
    }

    private function report(array $report, int $code): int
    {
        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        } else {
            $this->info('Identity candidate inventory: '.$report['status']);
            foreach ($report as $key => $value) {
                if (is_int($value)) {
                    $this->line(str_replace('_', ' ', $key).': '.$value);
                }
            }
            $this->line($report['notice']);
        }

        return $code;
    }
}
