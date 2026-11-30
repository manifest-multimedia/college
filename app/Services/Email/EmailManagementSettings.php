<?php

namespace App\Services\Email;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class EmailManagementSettings
{
    public const KEY = 'email_management.connection';

    public function values(): array
    {
        $defaults = config('email_management');
        try {
            if (! Schema::hasTable('system_settings')) {
                return $defaults;
            }
            $stored = DB::table('system_settings')->where('key', self::KEY)->value('value');
            if ($stored === null) {
                return $defaults;
            }

            return array_replace($defaults, json_decode(Crypt::decryptString($stored), true, 512, JSON_THROW_ON_ERROR));
        } catch (\Throwable) {
            // Never expose a half-configured or unreadable integration.
            return array_replace($defaults, ['enabled' => false, 'api_key' => '']);
        }
    }

    public function publicValues(): array
    {
        $values = $this->values();
        unset($values['api_key']);
        $values['has_api_key'] = $this->values()['api_key'] !== '';

        return $values;
    }

    public function enabled(): bool
    {
        $v = $this->values();

        return filter_var($v['enabled'], FILTER_VALIDATE_BOOL)
            && $this->validUrl($v['url']) && filled($v['api_key']) && count($v['domains']) > 0;
    }

    public function validUrl(string $url): bool
    {
        $parts = parse_url($url);

        return filter_var($url, FILTER_VALIDATE_URL) && ($parts['scheme'] ?? '') === 'https'
            && ! isset($parts['user']) && ! isset($parts['pass'])
            && ! isset($parts['query']) && ! isset($parts['fragment'])
            && in_array($parts['path'] ?? '', ['', '/'], true);
    }

    public function save(array $data): void
    {
        $old = $this->values();
        $data['api_key'] = filled($data['api_key'] ?? null) ? trim($data['api_key']) : $old['api_key'];
        $data['domains'] = array_values(array_unique(array_map(fn ($domain) => strtolower(trim($domain)), $data['domains'])));
        $data['url'] = rtrim(trim($data['url'] ?? ''), '/');
        if ($data['enabled'] && (! $this->validUrl($data['url']) || blank($data['api_key']) || $data['domains'] === [])) {
            throw ValidationException::withMessages(['connection' => 'Provide an HTTPS server address, API key, and at least one managed domain before enabling this module.']);
        }
        DB::table('system_settings')->updateOrInsert(['key' => self::KEY], [
            'value' => Crypt::encryptString(json_encode($data, JSON_THROW_ON_ERROR)),
            'type' => 'encrypted', 'group' => 'email_management', 'is_active' => true,
            'description' => 'Email Management connection and client entitlement. Managed by platform System users.',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function domains(): array
    {
        return array_values(array_unique(array_map('strtolower', $this->values()['domains'])));
    }

    public function assertDomain(string $domain): void
    {
        abort_unless($this->enabled(), 404);
        abort_unless(in_array(strtolower($domain), $this->domains(), true), 403);
    }
}
