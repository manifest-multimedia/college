<?php

namespace App\Http\Controllers\Email;

use App\Http\Controllers\Controller;
use App\Http\Requests\Email\MailboxRequest;
use App\Services\Email\EmailManagementSettings;
use App\Services\Email\MailcowClient;
use App\Services\Email\MailcowException;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class MailboxController extends Controller
{
    public function index(Request $request, MailcowClient $client, EmailManagementSettings $settings)
    {
        $filters = $request->validate(['search' => 'nullable|string|max:100', 'domain' => ['nullable', Rule::in($settings->domains())], 'status' => ['nullable', Rule::in(['0', '1', '2'])], 'page' => ['nullable', 'integer', 'min:1', 'max:1000000']]);
        $error = null;
        try {
            $all = collect($client->mailboxes());
        } catch (MailcowException $exception) {
            $all = collect();
            $error = $exception->getMessage();
        }
        $filtered = $all->filter(fn ($mailbox) => (empty($filters['domain']) || $mailbox['domain'] === $filters['domain'])
            && (! isset($filters['status']) || $filters['status'] === '' || $mailbox['active'] === (int) $filters['status'])
            && (empty($filters['search']) || str_contains(mb_strtolower($mailbox['address'].' '.$mailbox['name']), mb_strtolower($filters['search'])))
        )->sortBy('address')->values();
        $page = max(1, (int) $request->input('page', 1));
        $mailboxes = new LengthAwarePaginator($filtered->forPage($page, 20), $filtered->count(), 20, $page, ['path' => $request->url(), 'query' => $request->query()]);
        $activity = DB::table('email_management_events')->whereIn('domain', $settings->domains())->latest('id')->limit(5)->get();

        return view('email-management.index', [
            'mailboxes' => $mailboxes, 'domains' => $settings->domains(), 'filters' => $filters, 'error' => $error,
            'total' => $all->count(), 'active' => $all->where('active', 1)->count(), 'usedMb' => $all->sum('used_bytes') / 1048576,
            'activity' => $activity,
        ]);
    }

    public function create(EmailManagementSettings $settings)
    {
        return view('email-management.form', ['mailbox' => null, 'settings' => $settings->publicValues()]);
    }

    public function edit(string $mailbox, MailcowClient $client, EmailManagementSettings $settings)
    {
        try {
            $profile = $client->mailbox($mailbox);
        } catch (MailcowException $exception) {
            return redirect()->route('email-management.index')->withErrors(['mailbox' => $exception->getMessage()]);
        }

        return view('email-management.form', ['mailbox' => $profile, 'settings' => $settings->publicValues()]);
    }

    public function store(MailboxRequest $request, MailcowClient $client)
    {
        try {
            $address = $client->create($request->validated(), $request->user()->id);
        } catch (MailcowException $exception) {
            return back()->withErrors(['mailbox' => $exception->getMessage()])->withInput($request->except(['password', 'password_confirmation', 'api_key']));
        }

        return redirect()->route('email-management.index')->with('email_status', 'Mailbox '.$address.' created. Share the initial password with its owner securely.');
    }

    public function update(MailboxRequest $request, string $mailbox, MailcowClient $client)
    {
        try {
            $client->update($mailbox, $request->validated(), $request->user()->id);
        } catch (MailcowException $exception) {
            return back()->withErrors(['mailbox' => $exception->getMessage()])->withInput($request->except(['password', 'password_confirmation', 'api_key']));
        }

        return redirect()->route('email-management.index')->with('email_status', 'Mailbox profile updated.');
    }
}
