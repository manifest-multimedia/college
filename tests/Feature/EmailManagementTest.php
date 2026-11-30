<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Email\EmailManagementSettings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class EmailManagementTest extends TestCase
{
    private const SECRET = 'private-mailcow-api-key-0001';

    private const PASSWORD = 'ExampleMailboxPassword!123';

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'email_tests', 'database.connections.email_tests' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
        ]]);
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        Http::preventStrayRequests();
        foreach ([
            '0001_01_01_000000_create_users_table.php',
            '2025_05_04_154455_create_permission_tables.php',
            '2025_12_28_160312_create_system_settings_table.php',
            '2026_11_30_000001_create_email_management_events_table.php',
        ] as $file) {
            (require database_path('migrations/'.$file))->up();
        }
        config(['email_management' => [
            'enabled' => true, 'url' => 'https://mail.example.test', 'api_key' => self::SECRET,
            'domains' => ['example.edu.gh'], 'default_quota_mb' => 1024, 'max_quota_mb' => 10240,
        ]]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        view()->getFinder()->prependLocation(base_path('tests/Fixtures/EmailViews'));
    }

    private function user(string $role = 'Administrator'): User
    {
        $user = User::create(['name' => 'Example Administrator', 'email' => 'user'.User::count().'@example.test', 'password' => 'password']);
        $user->assignRole(Role::withoutEvents(fn () => Role::findOrCreate($role, 'web')));

        return $user;
    }

    private function mailbox(array $overrides = []): array
    {
        return $overrides + [
            'username' => 'admissions@example.edu.gh', 'domain' => 'example.edu.gh', 'name' => 'Admissions Office',
            'active_int' => 1, 'quota' => 1073741824, 'quota_used' => 104857600, 'messages' => 42, 'max_new_quota' => 10737418240,
        ];
    }

    private function payload(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'New Team Member', 'local_part' => 'new.member', 'domain' => 'example.edu.gh',
            'quota_mb' => 1024, 'active' => 1, 'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD, 'force_pw_update' => 1,
        ];
    }

    private function fakeServer(array $mailboxes = [], mixed $writeResult = null): void
    {
        Http::fake([
            'https://mail.example.test/api/v1/get/domain/*' => Http::response(['domain_name' => 'example.edu.gh', 'active_int' => 1, 'mboxes_left' => 20, 'max_new_mailbox_quota' => 10737418240]),
            'https://mail.example.test/api/v1/get/mailbox/all/*' => Http::response($mailboxes),
            'https://mail.example.test/api/v1/get/mailbox/*' => Http::response($this->mailbox()),
            'https://mail.example.test/api/v1/add/*' => Http::response($writeResult ?? [['type' => 'success', 'msg' => ['mailbox_added']]]),
            'https://mail.example.test/api/v1/edit/*' => Http::response($writeResult ?? [['type' => 'success', 'msg' => ['mailbox_modified']]]),
        ]);
    }

    public function test_disabled_client_has_no_routes_or_menu_even_for_system_users(): void
    {
        config(['email_management.enabled' => false]);
        $this->actingAs($this->user('System'))->get(route('email-management.index'))->assertNotFound();
        $this->post(route('email-management.store'), $this->payload())->assertNotFound();
        $this->actingAs($this->user())->get(route('email-management.create'))->assertNotFound();
        $html = view('components.app.email-management-menu')->render();
        $this->assertStringNotContainsString('Email Management', $html);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'mail.example.test'));
    }

    public function test_students_and_ordinary_staff_cannot_manage_mailboxes(): void
    {
        foreach (['Student', 'Lecturer', 'Finance Manager'] as $role) {
            $this->actingAs($this->user($role))->get(route('email-management.index'))->assertForbidden();
            $this->post(route('email-management.store'), $this->payload())->assertForbidden();
            $this->assertStringNotContainsString('Email Management', view('components.app.email-management-menu')->render());
        }
    }

    public function test_guest_requires_login(): void
    {
        $this->get(route('email-management.index'))->assertRedirect();
    }

    public function test_delegated_permission_grants_mailbox_management_but_not_connection_settings(): void
    {
        $user = $this->user('Staff');
        $user->givePermissionTo(Permission::findByName('email.manage mailboxes', 'web'));
        $this->fakeServer();
        $this->actingAs($user)->get(route('email-management.index'))->assertOk();
        $this->get(route('email-management.connection'))->assertForbidden();
        $this->put(route('email-management.connection.update'), ['enabled' => 1])->assertForbidden();
    }

    public function test_listing_filters_foreign_domains_and_never_exposes_provider_private_fields(): void
    {
        $this->fakeServer([
            $this->mailbox(['password' => 'provider-private-password', 'sender_acl' => ['*']]),
            $this->mailbox(['username' => 'foreign@other.edu.gh', 'domain' => 'other.edu.gh', 'name' => 'Other Institution']),
        ]);
        $response = $this->actingAs($this->user())->get(route('email-management.index'));
        $response->assertOk()->assertSee('Admissions Office')->assertDontSee('Other Institution')->assertDontSee('provider-private-password')->assertDontSee(self::SECRET);
        $response->assertViewHas('total', 1);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/get/mailbox/all/') && $request->header('X-API-Key') === [self::SECRET]);
    }

    public function test_create_uses_scoped_payload_and_records_audit_without_passwords(): void
    {
        $this->fakeServer();
        $user = $this->user();
        $this->actingAs($user)->post(route('email-management.store'), $this->payload(['sender_acl' => ['*'], 'superadmin' => 1]))->assertRedirect(route('email-management.index'));
        Http::assertSent(function ($request) {
            return str_ends_with($request->url(), '/add/mailbox') && $request['domain'] === 'example.edu.gh'
                && $request['password'] === self::PASSWORD && $request['password2'] === self::PASSWORD
                && $request['quota'] === 1024 && ! isset($request['sender_acl']) && ! isset($request['superadmin']);
        });
        $row = DB::table('email_management_events')->first();
        $this->assertSame('succeeded', $row->outcome);
        $this->assertSame($user->id, $row->user_id);
        $this->assertStringNotContainsString(self::PASSWORD, json_encode($row));
        $this->assertStringNotContainsString(self::SECRET, json_encode($row));
        $this->assertNull(session()->getOldInput('password'));
    }

    public function test_foreign_domain_create_and_edit_are_blocked_before_api_calls(): void
    {
        $this->actingAs($this->user());
        $this->post(route('email-management.store'), $this->payload(['domain' => 'other.edu.gh']))->assertSessionHasErrors('domain');
        $this->get(route('email-management.edit', 'foreign@other.edu.gh'))->assertForbidden();
        $this->patch(route('email-management.update', 'foreign@other.edu.gh'), ['name' => 'Name', 'quota_mb' => 1024, 'active' => 1])->assertForbidden();
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'mail.example.test'));
        $this->assertSame(0, DB::table('email_management_events')->count());
    }

    public function test_profile_edit_without_new_password_keeps_password_and_other_provider_attributes(): void
    {
        $this->fakeServer();
        $this->actingAs($this->user())->patch(route('email-management.update', 'admissions@example.edu.gh'), [
            'name' => 'Updated Display Name', 'quota_mb' => 2048, 'active' => 2, 'password' => '', 'force_pw_update' => 1,
            'sender_acl' => ['*'], 'authsource' => 'ldap',
        ])->assertRedirect(route('email-management.index'));
        Http::assertSent(function ($request) {
            return str_ends_with($request->url(), '/edit/mailbox')
                && $request['items'] === ['admissions@example.edu.gh']
                && $request['attr'] === ['name' => 'Updated Display Name', 'quota' => 2048, 'active' => 2];
        });
    }

    public function test_explicit_password_reset_includes_only_confirmed_password_and_selected_profile(): void
    {
        $this->fakeServer();
        $this->actingAs($this->user())->patch(route('email-management.update', 'admissions@example.edu.gh'), [
            'name' => 'Admissions', 'quota_mb' => 1024, 'active' => 1, 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD, 'force_pw_update' => 1,
        ])->assertRedirect(route('email-management.index'));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/edit/mailbox') && $request['attr']['password'] === self::PASSWORD && $request['attr']['force_pw_update'] === 1);
    }

    public function test_validation_never_flashes_credentials_and_no_write_is_sent(): void
    {
        $this->actingAs($this->user())->from(route('email-management.create'))->post(route('email-management.store'), $this->payload(['name' => '']))
            ->assertRedirect(route('email-management.create'))->assertSessionHasErrors('name');
        $this->assertNull(session()->getOldInput('password'));
        $this->assertNull(session()->getOldInput('password_confirmation'));
        Http::assertNotSent(fn ($request) => $request->method() === 'POST' && str_contains($request->url(), 'mail.example.test'));
    }

    public function test_mailcow_http_200_rejection_is_not_reported_as_success_or_leaked(): void
    {
        $this->fakeServer(writeResult: [['type' => 'danger', 'msg' => ['password_policy', self::PASSWORD, self::SECRET]]]);
        $this->actingAs($this->user())->from(route('email-management.create'))->post(route('email-management.store'), $this->payload())->assertSessionHasErrors('mailbox');
        $this->assertStringNotContainsString(self::PASSWORD, json_encode(session('errors')->all()));
        $this->assertStringNotContainsString(self::SECRET, json_encode(session('errors')->all()));
        $this->assertSame('failed', DB::table('email_management_events')->value('outcome'));
    }

    public function test_timeouts_are_not_retried_and_are_audited_as_unconfirmed(): void
    {
        Http::fake([
            'https://mail.example.test/api/v1/get/domain/*' => Http::response(['domain_name' => 'example.edu.gh', 'active_int' => 1, 'mboxes_left' => 20, 'max_new_mailbox_quota' => 10737418240]),
            'https://mail.example.test/api/v1/add/*' => fn () => throw new ConnectionException('secret provider details'),
        ]);
        $this->actingAs($this->user())->post(route('email-management.store'), $this->payload())->assertSessionHasErrors('mailbox');
        $this->assertSame('unknown', DB::table('email_management_events')->value('outcome'));
        $writes = Http::recorded(fn ($request) => str_contains($request->url(), '/add/mailbox'));
        // Laravel records only completed fake requests; an exception must not retry.
        $this->assertLessThanOrEqual(1, $writes->count());
    }

    public function test_quota_cannot_be_reduced_below_usage_or_above_the_client_limit(): void
    {
        $this->fakeServer();
        $this->actingAs($this->user());
        $this->patch(route('email-management.update', 'admissions@example.edu.gh'), ['name' => 'Admissions', 'quota_mb' => 50, 'active' => 1])->assertSessionHasErrors('mailbox');
        $this->patch(route('email-management.update', 'admissions@example.edu.gh'), ['name' => 'Admissions', 'quota_mb' => 20000, 'active' => 1])->assertSessionHasErrors('mailbox');
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/edit/mailbox'));
    }

    public function test_system_can_store_encrypted_settings_without_rendering_or_flashing_the_key(): void
    {
        $this->actingAs($this->user('System'));
        $data = ['enabled' => 1, 'url' => 'https://mail.example.test', 'api_key' => self::SECRET, 'domains' => "Example.edu.gh\nexample.edu.gh", 'default_quota_mb' => 512, 'max_quota_mb' => 2048];
        $this->put(route('email-management.connection.update'), $data)->assertRedirect(route('email-management.connection'))->assertSessionHasNoErrors();
        $stored = DB::table('system_settings')->where('key', EmailManagementSettings::KEY)->value('value');
        $this->assertStringNotContainsString(self::SECRET, $stored);
        $this->assertSame(self::SECRET, json_decode(Crypt::decryptString($stored), true)['api_key']);
        $this->get(route('email-management.connection'))->assertOk()->assertDontSee(self::SECRET)->assertSee('Configured');
        $data['api_key'] = '';
        $this->put(route('email-management.connection.update'), $data)->assertSessionHasNoErrors();
        $this->assertSame(self::SECRET, app(EmailManagementSettings::class)->values()['api_key']);
        $data['api_key'] = self::SECRET;
        $data['url'] = 'http://insecure.example.test';
        $this->put(route('email-management.connection.update'), $data)->assertSessionHasErrors('url');
        $this->assertNull(session()->getOldInput('api_key'));
    }

    public function test_administrator_cannot_enable_a_disabled_client_or_change_connection(): void
    {
        $this->actingAs($this->user());
        $this->put(route('email-management.connection.update'), ['enabled' => 1])->assertForbidden();
        $this->post(route('email-management.connection.test'))->assertForbidden();
        $this->assertFalse(DB::table('system_settings')->where('key', EmailManagementSettings::KEY)->exists());
    }

    public function test_list_errors_display_unavailable_not_a_misleading_empty_state(): void
    {
        Http::fake(['https://mail.example.test/*' => Http::response(['error' => self::SECRET], 503)]);
        $this->actingAs($this->user())->get(route('email-management.index'))->assertOk()->assertSee('Mailboxes could not be loaded')->assertDontSee('No mailboxes yet')->assertDontSee(self::SECRET);
    }

    public function test_search_domain_and_status_filters_are_applied_to_visible_mailboxes(): void
    {
        $this->fakeServer([$this->mailbox(), $this->mailbox(['username' => 'finance@example.edu.gh', 'name' => 'Finance', 'active_int' => 0])]);
        $this->actingAs($this->user())->get(route('email-management.index', ['search' => 'finance', 'status' => '0']))
            ->assertOk()->assertSee('finance@example.edu.gh')->assertDontSee('admissions@example.edu.gh');
    }

    public function test_forms_render_and_existing_profile_values_are_shown_without_any_secret(): void
    {
        $this->fakeServer();
        $this->actingAs($this->user())->get(route('email-management.create'))->assertOk()->assertSee('@example.edu.gh')->assertSee('Initial password')->assertDontSee(self::SECRET);
        $this->get(route('email-management.edit', 'admissions@example.edu.gh'))->assertOk()->assertSee('Admissions Office')->assertSee('Reset password (optional)')->assertDontSee(self::SECRET);
    }

    public function test_connection_test_only_reads_scoped_domains_and_mailboxes(): void
    {
        $this->fakeServer();
        $this->actingAs($this->user('System'))->post(route('email-management.connection.test'))->assertSessionHasNoErrors();
        Http::assertSentCount(2);
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }

    public function test_existing_unlimited_mailbox_can_be_renamed_without_changing_its_allocation(): void
    {
        Http::fake([
            'https://mail.example.test/api/v1/get/mailbox/*' => Http::response($this->mailbox(['quota' => 0])),
            'https://mail.example.test/api/v1/edit/*' => Http::response([['type' => 'success']]),
        ]);
        $this->actingAs($this->user())->patch(route('email-management.update', 'admissions@example.edu.gh'), ['name' => 'Updated', 'quota_mb' => 0, 'active' => 1])->assertSessionHasNoErrors();
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/edit/mailbox') && $request['attr']['quota'] === 0);
    }

    public function test_domain_capacity_is_checked_before_creating_a_mailbox(): void
    {
        Http::fake(['https://mail.example.test/api/v1/get/domain/*' => Http::response(['domain_name' => 'example.edu.gh', 'active_int' => 1, 'mboxes_left' => 0])]);
        $this->actingAs($this->user())->post(route('email-management.store'), $this->payload())->assertSessionHasErrors('mailbox');
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/add/mailbox'));
        $this->assertSame(0, DB::table('email_management_events')->count());
    }

    public function test_partial_server_success_is_unconfirmed_rather_than_safe_to_repeat(): void
    {
        $this->fakeServer(writeResult: [['type' => 'success'], ['type' => 'danger']]);
        $this->actingAs($this->user())->post(route('email-management.store'), $this->payload())->assertSessionHasErrors('mailbox');
        $this->assertSame('unknown', DB::table('email_management_events')->value('outcome'));
    }

    public function test_connection_rejects_embedded_credentials_and_redirects_without_leaking_keys(): void
    {
        $this->assertFalse(app(EmailManagementSettings::class)->validUrl('https://username:password@mail.example.test'));
        $this->assertFalse(app(EmailManagementSettings::class)->validUrl('https://mail.example.test/api?token=example'));
        Http::fake(['https://mail.example.test/*' => Http::response('', 302, ['Location' => 'https://foreign.example.test/'])]);
        $this->actingAs($this->user())->get(route('email-management.index'))->assertSee('Mailboxes could not be loaded');
        Http::assertSentCount(1);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'foreign.example.test'));
    }

    public function test_profile_only_edit_still_works_for_a_mailbox_over_its_existing_quota(): void
    {
        Http::fake([
            'https://mail.example.test/api/v1/get/mailbox/*' => Http::response($this->mailbox(['quota_used' => 2147483648])),
            'https://mail.example.test/api/v1/edit/*' => Http::response([['type' => 'success']]),
        ]);
        $this->actingAs($this->user())->patch(route('email-management.update', 'admissions@example.edu.gh'), ['name' => 'Updated', 'quota_mb' => 1024, 'active' => 1])->assertSessionHasNoErrors();
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/edit/mailbox') && $request['attr']['name'] === 'Updated');
    }

    public function test_zero_available_domain_storage_cannot_be_treated_as_unlimited_capacity(): void
    {
        Http::fake(['https://mail.example.test/api/v1/get/domain/*' => Http::response(['domain_name' => 'example.edu.gh', 'active_int' => 1, 'mboxes_left' => 20, 'max_new_mailbox_quota' => 0])]);
        $this->actingAs($this->user())->post(route('email-management.store'), $this->payload())->assertSessionHasErrors('mailbox');
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/add/mailbox'));
    }

    public function test_corrupt_connection_settings_fail_closed(): void
    {
        DB::table('system_settings')->insert(['key' => EmailManagementSettings::KEY, 'value' => 'corrupt', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertFalse(app(EmailManagementSettings::class)->enabled());
        $this->actingAs($this->user('System'))->get(route('email-management.index'))->assertNotFound();
    }
}
