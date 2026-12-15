<?php

namespace App\Services\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

class IncidentReporter
{
    public function report(Throwable $exception): void
    {
        if (! app()->environment('production') || ! config('support.incident_reporting')) {
            return;
        }

        try {
            $request = app()->bound('request') ? app('request') : null;
            $reference = (string) Str::uuid();
            $request?->attributes->set('support_incident_reference', $reference);
            $file = $exception->getFile();
            $location = str_starts_with($file, base_path().DIRECTORY_SEPARATOR)
                ? substr($file, strlen(base_path()) + 1) : basename($file);
            // Only static diagnostic fields; never include messages, arguments,
            // request URLs, payloads, headers, user identity or stack traces.
            $diagnostics = [
                'Reference' => $reference,
                'Institution' => config('branding.institution.name') ?: config('app.name'),
                'Host' => parse_url((string) config('app.url'), PHP_URL_HOST),
                'UTC time' => now('UTC')->toIso8601String(),
                'Exception' => get_class($exception),
                'Source' => $location.':'.$exception->getLine(),
                'Laravel' => app()->version(),
                'PHP' => PHP_VERSION,
            ];
            Log::error('Support incident recorded', $diagnostics);
            $fingerprint = hash('sha256', implode('|', [$diagnostics['Host'], $diagnostics['Exception'], $diagnostics['Source']]));
            // File cache is independent of the application database and Redis.
            if (! Cache::store('file')->add('support-incident:'.$fingerprint, true, (int) config('support.cooldown_seconds'))) {
                return;
            }
            // Send after the HTTP response, including failed responses. Never
            // make a support mail outage replace the original exception.
            \Illuminate\Support\defer(function () use ($diagnostics, $fingerprint) {
                try {
                    $body = implode("\n", array_map(fn ($key, $value) => $key.': '.$value, array_keys($diagnostics), $diagnostics));
                    Mail::mailer('support')->raw($body, function ($mail) use ($diagnostics) {
                        $mail->to(config('support.email'))->subject('College360 server incident '.$diagnostics['Reference']);
                        if (config('support.from_address')) {
                            $mail->from(config('support.from_address'));
                        }
                    });
                } catch (Throwable) {
                    try {
                        Cache::store('file')->forget('support-incident:'.$fingerprint);
                        Log::warning('Support incident email failed', ['reference' => $diagnostics['Reference']]);
                    } catch (Throwable) {
                        // Preserve the original error even if logging is unavailable.
                    }
                }
            })->always();
        } catch (Throwable) {
            // Error reporting must never throw a second exception.
        }
    }
}
