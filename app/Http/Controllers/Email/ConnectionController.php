<?php

namespace App\Http\Controllers\Email;

use App\Http\Controllers\Controller;
use App\Http\Requests\Email\ConnectionRequest;
use App\Services\Email\EmailManagementSettings;
use App\Services\Email\MailcowClient;
use App\Services\Email\MailcowException;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class ConnectionController extends Controller
{
    public function edit(EmailManagementSettings $settings)
    {
        return view('email-management.connection', ['settings' => $settings->publicValues()]);
    }

    public function update(ConnectionRequest $request, EmailManagementSettings $settings)
    {
        try {
            $settings->save($request->validated());
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors())->withInput($request->except('api_key'));
        }
        Log::info('Email Management entitlement updated', ['actor_id' => $request->user()->id, 'enabled' => $settings->enabled(), 'domains' => $settings->domains()]);

        return redirect()->route('email-management.connection')->with('email_status', 'Email Management settings saved.');
    }

    public function test(MailcowClient $client, EmailManagementSettings $settings)
    {
        if (! $settings->enabled()) {
            return back()->withErrors(['connection' => 'Save a complete connection and enable this client before testing.']);
        }
        try {
            foreach ($settings->domains() as $domain) {
                $client->domain($domain);
            }
            $client->mailboxes();
        } catch (MailcowException $exception) {
            return back()->withErrors(['connection' => $exception->getMessage()]);
        }

        return back()->with('email_status', 'Connection verified. All managed domains are accessible.');
    }
}
