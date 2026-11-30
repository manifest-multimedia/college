<?php

namespace App\Services\Email;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;

class MailcowClient
{
    public function __construct(private EmailManagementSettings $settings) {}

    public function mailboxes(): array
    {
        abort_unless($this->settings->enabled(), 404);
        $rows = $this->read('get/mailbox/all/'.rawurlencode(implode(',', $this->settings->domains())));
        $mailboxes = [];
        foreach ($rows as $row) {
            if (! is_array($row) || ! isset($row['username'])) {
                continue;
            }
            $address = strtolower((string) $row['username']);
            $domain = substr(strrchr($address, '@') ?: '', 1);
            // Mailcow can return all domains for an unknown domain. Filter again here.
            if (! in_array($domain, $this->settings->domains(), true) || strtolower((string) ($row['domain'] ?? '')) !== $domain) {
                continue;
            }
            $mailboxes[] = $this->profile($row);
        }

        return $mailboxes;
    }

    public function mailbox(string $address): array
    {
        $address = $this->address($address);
        $row = $this->read('get/mailbox/'.rawurlencode($address));
        abort_unless(strtolower((string) ($row['username'] ?? '')) === $address, 404);
        abort_unless(strtolower((string) ($row['domain'] ?? '')) === substr(strrchr($address, '@'), 1), 404);

        return $this->profile($row);
    }

    public function domain(string $domain): array
    {
        $this->settings->assertDomain($domain);
        $row = $this->read('get/domain/'.rawurlencode($domain));
        if (strtolower((string) ($row['domain_name'] ?? '')) !== $domain) {
            throw new MailcowException('The managed domain is unavailable. Ask your administrator to check the email connection.');
        }

        return $row;
    }

    public function create(array $data, int $actor): string
    {
        $domain = strtolower($data['domain']);
        $this->settings->assertDomain($domain);
        $address = $this->address(strtolower($data['local_part']).'@'.$domain);
        $domainInfo = $this->domain($domain);
        if ((int) ($domainInfo['active_int'] ?? $domainInfo['active'] ?? 0) !== 1 || (int) ($domainInfo['mboxes_left'] ?? 0) < 1) {
            throw new MailcowException('This domain is inactive or has reached its mailbox limit. Contact your administrator.');
        }
        $this->validateQuota($data['quota_mb'], (int) ($domainInfo['max_new_mailbox_quota'] ?? 0));
        $payload = [
            'local_part' => strtolower($data['local_part']), 'domain' => $domain, 'name' => $data['name'],
            'quota' => (int) $data['quota_mb'], 'password' => $data['password'], 'password2' => $data['password'],
            'active' => (int) $data['active'], 'force_pw_update' => (int) ($data['force_pw_update'] ?? false),
        ];
        $this->write('add/mailbox', $payload, $address, $actor, 'created', ['name', 'quota', 'active', 'password', 'force_pw_update']);

        return $address;
    }

    public function update(string $address, array $data, int $actor): void
    {
        $address = $this->address($address);
        $current = $this->mailbox($address);
        if ((int) $data['quota_mb'] !== (int) ceil($current['quota_bytes'] / 1048576)) {
            $this->validateQuota($data['quota_mb'], $current['max_quota_bytes']);
            if ((int) $data['quota_mb'] * 1048576 < $current['used_bytes']) {
                throw new MailcowException('Storage allowance cannot be reduced below the mailbox’s current usage.');
            }
        }
        $attributes = ['name' => $data['name'], 'quota' => (int) $data['quota_mb'], 'active' => (int) $data['active']];
        if (filled($data['password'] ?? null)) {
            $attributes += ['password' => $data['password'], 'password2' => $data['password'], 'force_pw_update' => (int) ($data['force_pw_update'] ?? false)];
        }
        $fields = array_values(array_diff(array_keys($attributes), ['password2']));
        $this->write('edit/mailbox', ['items' => [$address], 'attr' => $attributes], $address, $actor, 'updated', $fields);
    }

    private function validateQuota(int $quota, int $serverLimit): void
    {
        if ($quota < 1 || $quota > (int) $this->settings->values()['max_quota_mb'] || ($quota * 1048576 > $serverLimit)) {
            throw new MailcowException('The storage allowance exceeds the available domain or mailbox limit. Choose a smaller amount.');
        }
    }

    private function address(string $address): string
    {
        $address = strtolower(trim($address));
        abort_unless(Validator::make(['address' => $address], ['address' => 'required|email|max:254'])->passes(), 404);
        $this->settings->assertDomain(substr(strrchr($address, '@'), 1));

        return $address;
    }

    private function profile(array $row): array
    {
        return [
            'address' => strtolower($row['username']), 'domain' => strtolower($row['domain']),
            'name' => mb_substr((string) ($row['name'] ?? ''), 0, 255),
            'active' => (int) ($row['active_int'] ?? $row['active'] ?? 0),
            'quota_bytes' => max(0, (int) ($row['quota'] ?? 0)), 'used_bytes' => max(0, (int) ($row['quota_used'] ?? 0)),
            'messages' => max(0, (int) ($row['messages'] ?? 0)),
            'max_quota_bytes' => max(0, (int) ($row['max_new_quota'] ?? 0)),
        ];
    }

    private function read(string $path): array
    {
        return $this->request('GET', $path);
    }

    private function write(string $path, array $payload, string $mailbox, int $actor, string $action, array $fields): void
    {
        // Audit first. A failed local audit must not trigger an unrecorded remote write.
        $event = DB::table('email_management_events')->insertGetId([
            'user_id' => $actor, 'action' => $action, 'mailbox' => $mailbox,
            'domain' => substr(strrchr($mailbox, '@'), 1), 'changed_fields' => json_encode($fields),
            'outcome' => 'pending', 'created_at' => now(), 'updated_at' => now(),
        ]);
        try {
            $this->request('POST', $path, $payload);
        } catch (MailcowException $exception) {
            DB::table('email_management_events')->where('id', $event)->update(['outcome' => $exception->uncertain ? 'unknown' : 'failed', 'updated_at' => now()]);
            throw $exception;
        }
        DB::table('email_management_events')->where('id', $event)->update(['outcome' => 'succeeded', 'updated_at' => now()]);
    }

    private function request(string $method, string $path, array $payload = []): array
    {
        abort_unless($this->settings->enabled(), 404);
        $config = $this->settings->values();
        try {
            $http = Http::acceptJson()->withHeaders(['X-API-Key' => $config['api_key']])
                ->withOptions(['allow_redirects' => false])->connectTimeout(5)->timeout(15);
            $url = rtrim($config['url'], '/').'/api/v1/'.$path;
            $response = $method === 'GET' ? $http->get($url) : $http->post($url, $payload);
        } catch (ConnectionException) {
            throw new MailcowException($method === 'POST'
                ? 'The email server did not confirm this change. Refresh the mailbox list before trying again.'
                : 'The email server is temporarily unavailable. Try refreshing in a moment.', $method === 'POST');
        }
        $body = $response->json();
        if (! $response->successful() || ! is_array($body)) {
            throw new MailcowException($method === 'POST'
                ? 'The email server did not confirm this change. Refresh the mailbox list before trying again.'
                : 'The email server could not be reached. Ask your administrator to check the connection.', $method === 'POST');
        }
        $messages = isset($body['type']) ? [$body] : array_filter($body, fn ($row) => is_array($row) && isset($row['type']));
        if ($method === 'POST' && count($messages) > 1 && collect($messages)->contains(fn ($message) => ($message['type'] ?? '') === 'success')
            && collect($messages)->contains(fn ($message) => ($message['type'] ?? '') !== 'success')) {
            throw new MailcowException('The email server confirmed only part of this change. Refresh the mailbox profile before trying again.', true);
        }
        foreach ($messages as $message) {
            if (($message['type'] ?? '') !== 'success') {
                // Never reflect raw server messages: they can contain submitted credentials.
                throw new MailcowException('The email server rejected the request. Check the address, password policy, and available mailbox storage.');
            }
        }
        if ($method === 'POST' && ($messages === [] || count($messages) !== count(array_filter($messages, fn ($row) => $row['type'] === 'success')))) {
            throw new MailcowException('The email server did not confirm this change. Refresh the mailbox list before trying again.', true);
        }

        return $body;
    }
}
