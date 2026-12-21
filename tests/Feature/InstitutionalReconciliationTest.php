<?php

namespace Tests\Feature;

use App\Models\Student;
use App\Models\User;
use App\Services\Authorization\AuthCentralIdentity;
use App\Services\Authorization\AuthCentralIdentityReview;
use App\Services\Authorization\InstitutionalReconciliation;
use App\Services\Authorization\UserAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class InstitutionalReconciliationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!app()->environment('testing') || DB::getDefaultConnection() !== 'mysql'
            || !preg_match('/^college_(?:test(?:_[a-z0-9_]+)?|acceptance_[a-z0-9_]+|authorization_ci(?:_[a-z0-9_]+)?)$/',DB::connection()->getDatabaseName())) {
            throw new \RuntimeException('Requires isolated authorization MySQL database.');
        }
        config(['authentication.method'=>'regular','authentication.authcentral.identity_namespace'=>'isolated-review',
            'authentication.authcentral.identity_review_enabled'=>false]);
        DB::beginTransaction();
    }

    protected function tearDown(): void
    {
        if (DB::connection()->transactionLevel() > 0) DB::rollBack();
        DB::purge('authcentral');
        parent::tearDown();
    }

    private function user(?string $role = null, array $attrs = []): User
    {
        $user = User::factory()->create(array_merge(['password'=>Hash::make('Local-review-password')],$attrs));
        if ($role) $user->assignRole(Role::firstOrCreate(['name'=>$role,'guard_name'=>'web']));
        return $user;
    }

    private function student(User $user, ?string $email, string $status = 'active'): Student
    {
        return Student::withoutEvents(fn()=>Student::create(['student_id'=>'SYNTH/INV/'.bin2hex(random_bytes(6)),
            'first_name'=>'Synthetic','last_name'=>'Inventory','user_id'=>$user->id,'status'=>$status,'email'=>$email]));
    }

    private function provider(): \Illuminate\Database\Connection
    {
        config(['authentication.method'=>'authcentral','authentication.authcentral.identity_review_enabled'=>true,
            'authentication.authcentral.api_url'=>'https://authcentral.example.test/api/v1/college/sso-identity',
            'authentication.authcentral.login_url'=>'https://authcentral.example.test/login',
            'database.connections.authcentral'=>['driver'=>'sqlite','database'=>':memory:','prefix'=>'']]);
        DB::purge('authcentral');
        $remote = DB::connection('authcentral');
        $remote->statement('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, status TEXT, email_verified_at TEXT)');
        return $remote;
    }

    public function test_local_inventory_classifies_revocation_and_correlated_student_link_without_writes(): void
    {
        $admin = $this->user('System');
        $candidate = $this->user();
        $this->student($candidate,$candidate->email);
        $revoked = $this->user('Student');
        $this->student($revoked,$revoked->email);
        app(UserAccess::class)->update($revoked,[],[],$admin->id,'Explicitly removed Student role');
        $mismatch = $this->user();
        $this->student($mismatch,'different@example.test');
        $inactive = $this->user();
        $this->student($inactive,$inactive->email,'inactive');
        $noLink = $this->user();
        $multiple = $this->user();
        $this->student($multiple,$multiple->email);
        $this->student($multiple,'second@example.test');
        $grant = Permission::firstOrCreate(['name'=>'Synthetic direct inventory','guard_name'=>'web']);
        $candidate->givePermissionTo($grant);
        $history = DB::table('authorization_change_logs')->count();
        $service = app(InstitutionalReconciliation::class);
        $rows = $service->rows($service->query()->whereIn('id',[$admin->id,$candidate->id,$revoked->id,$mismatch->id,$inactive->id,$noLink->id,$multiple->id])->get(),true)->keyBy(fn($row)=>$row['user']->id);
        $this->assertSame('assigned',$rows[$admin->id]['role_state']);
        $this->assertSame('student_candidate',$rows[$candidate->id]['role_state']);
        $this->assertSame('recorded_revocation',$rows[$revoked->id]['role_state']);
        $this->assertSame('student_email_mismatch',$rows[$mismatch->id]['role_state']);
        $this->assertSame('inactive_student',$rows[$inactive->id]['role_state']);
        $this->assertSame('unlinked',$rows[$noLink->id]['role_state']);
        $this->assertSame('multiple_students',$rows[$multiple->id]['role_state']);
        $this->assertSame('regular',$rows[$candidate->id]['identity_state']);
        $this->assertSame(1,$rows[$candidate->id]['direct_permissions']);
        $this->assertSame($history,DB::table('authorization_change_logs')->count());
        $this->assertFalse($candidate->fresh()->hasRole('Student'));
        $this->actingAs($candidate)->get(route('settings.institutional-reconciliation'))->assertForbidden();
        $this->actingAs($admin)->get(route('settings.institutional-reconciliation',['account'=>$revoked->id]))->assertOk()->assertSee('Recorded removal of roles');
        $this->get(route('settings.role-reconciliation'))->assertOk()->assertSee('Recorded removal of roles');
        $this->post(route('settings.role-reconciliation.preview'),['users'=>[$mismatch->id]])->assertStatus(409);
        $inventory = $service->inventory(true);
        $this->assertSame($inventory['total_accounts'],array_sum($inventory['role_states']));
        $this->assertSame($inventory['total_accounts'],array_sum($inventory['identity_states']));
        $this->assertStringNotContainsString($candidate->email,json_encode($inventory));
    }

    public function test_provider_inventory_separates_binding_conflicts_candidates_and_unavailable(): void
    {
        $remote = $this->provider();
        $identity = app(AuthCentralIdentity::class);
        $verified = $this->user('Staff');
        $missing = $this->user();
        $inactive = $this->user();
        $wrongEmail = $this->user();
        $candidate = $this->user();
        $ambiguous = $this->user();
        $unmatched = $this->user();
        $wrongIssuer = $this->user();
        foreach ([[$verified,1001],[$missing,1002],[$inactive,1003],[$wrongEmail,1004],[$wrongIssuer,1005]] as [$local,$external]) $identity->bindVerified($local->id,$external);
        DB::table('users')->where('id',$wrongIssuer->id)->update(['authcentral_issuer'=>'other-institution']);
        foreach ([[1001,$verified->email,'active'],[1003,$inactive->email,'inactive'],[1004,'other@example.test','active'],
            [1006,$candidate->email,'active'],[1007,$ambiguous->email,'active'],[1008,$ambiguous->email,'active']] as [$id,$email,$status]) {
            $remote->table('users')->insert(['id'=>$id,'email'=>$email,'status'=>$status,'email_verified_at'=>now()]);
        }
        $service = app(InstitutionalReconciliation::class);
        $users = $service->query()->whereIn('id',[$verified->id,$missing->id,$inactive->id,$wrongEmail->id,$candidate->id,$ambiguous->id,$unmatched->id,$wrongIssuer->id])->get();
        $rows = $service->rows($users,true)->keyBy(fn($row)=>$row['user']->id);
        foreach ([[$verified,'verified'],[$missing,'remote_missing'],[$inactive,'remote_inactive'],[$wrongEmail,'remote_mismatch'],
            [$candidate,'email_candidate'],[$ambiguous,'ambiguous_candidate'],[$unmatched,'no_email_candidate'],[$wrongIssuer,'issuer_mismatch']] as [$account,$state]) {
            $this->assertSame($state,$rows[$account->id]['identity_state']);
        }
        $this->assertNull($candidate->fresh()->authcentral_user_id);
        DB::purge('authcentral');
        config(['database.connections.authcentral'=>['driver'=>'sqlite','database'=>':memory:','prefix'=>'']]);
        $unknown = $service->rows($users,true)->keyBy(fn($row)=>$row['user']->id);
        $this->assertSame('provider_unavailable',$unknown[$verified->id]['identity_state']);
        $this->assertSame('provider_unavailable',$unknown[$candidate->id]['identity_state']);
    }

    private function submitThroughCallback(User $target, int $external): int
    {
        config(['authentication.authcentral.sso_signin_enabled'=>false,
            'authentication.authcentral.identity_link_pilot_user_id'=>(string)$target->id]);
        $response = $this->actingAs($target)->post(route('authcentral.link.start'),['password'=>'Local-review-password'])->assertRedirect();
        parse_str(parse_url($response->headers->get('Location'),PHP_URL_QUERY),$params);
        $this->assertArrayHasKey('state',$params);
        $mock = new \GuzzleHttp\Handler\MockHandler([
            new \GuzzleHttp\Psr7\Response(200,[],json_encode(['user'=>['id'=>$external,'email'=>$target->email,'status'=>'active','email_verified_at'=>now()->toIso8601String()]])),
        ]);
        $this->app->instance(\GuzzleHttp\Client::class,new \GuzzleHttp\Client(['handler'=>\GuzzleHttp\HandlerStack::create($mock)]));
        $this->get(route('auth.callback',['token'=>'synthetic-token','state'=>$params['state']]))->assertRedirect(route('dashboard'));
        return (int)DB::table('authcentral_identity_reviews')->where('user_id',$target->id)->orderByDesc('id')->value('id');
    }

    public function test_link_only_pilot_restricts_proof_to_the_approved_account(): void
    {
        $this->provider();
        $target = $this->user('Student');
        $this->student($target, $target->email);
        $other = $this->user('Student');
        $this->student($other, $other->email);
        config(['authentication.authcentral.sso_signin_enabled'=>false]);
        $this->actingAs($other)->get(route('authcentral.link'))->assertForbidden();
        $this->post(route('authcentral.link.start'), ['password'=>'Local-review-password'])->assertSessionHasErrors('password');
        config(['authentication.authcentral.identity_link_pilot_user_id'=>(string)$target->id]);
        $this->post(route('authcentral.link.start'), ['password'=>'Local-review-password'])->assertSessionHasErrors('password');
        $this->actingAs($target)->post(route('authcentral.link.start'), ['password'=>'Local-review-password'])->assertRedirect();
        $this->assertSame('review', session('authcentral_link_intent.mode'));
        $this->assertNull($target->fresh()->authcentral_user_id);
        $this->assertNull($other->fresh()->authcentral_user_id);
    }

    public function test_privileged_identity_requires_dual_proof_independent_review_and_never_changes_access(): void
    {
        $remote = $this->provider();
        $target = $this->user('System');
        $reviewer = $this->user('System');
        $staff = $this->user('Staff');
        $grant = Permission::firstOrCreate(['name'=>'Synthetic identity grant','guard_name'=>'web']);
        $target->givePermissionTo($grant);
        $original = $target->password;
        $remote->table('users')->insert(['id'=>1122,'email'=>$target->email,'status'=>'active','email_verified_at'=>now()]);
        $id = $this->submitThroughCallback($target,1122);
        $this->assertGreaterThan(0,$id);
        $this->assertNull($target->fresh()->authcentral_user_id);
        $this->assertDatabaseHas('authcentral_identity_reviews',['id'=>$id,'status'=>'pending','external_id'=>1122]);
        $data = ['token'=>'no-preview','decision'=>'approve','confirm'=>'1','reason'=>'Verified synthetic institutional identity','password'=>'Local-review-password'];
        $url = route('settings.institutional-reconciliation.decide',$id);
        $this->post($url,$data)->assertForbidden(); // cannot approve your own link
        $this->actingAs($staff)->post($url,$data)->assertForbidden();
        $this->actingAs($reviewer)->post($url,$data)->assertStatus(409);
        $this->get(route('settings.institutional-reconciliation.preview',$id))->assertOk()->assertSee('Effective permissions');
        $data['token'] = session('identity_review_preview.token');
        $this->post($url,array_merge($data,['password'=>'wrong']))->assertForbidden();
        $this->get(route('settings.institutional-reconciliation'))->assertOk()->assertSee('Verified identity requests');
        $this->post($url,$data)->assertRedirect(route('settings.institutional-reconciliation'));
        $this->assertSame(1122,(int)$target->fresh()->authcentral_user_id);
        $this->assertTrue($target->fresh()->hasRole('System'));
        $this->assertTrue($target->fresh()->hasDirectPermission($grant));
        $this->assertSame($original,$target->fresh()->password);
        $this->assertDatabaseHas('authcentral_identity_reviews',['id'=>$id,'status'=>'approved','reviewer_id'=>$reviewer->id]);
        $this->assertDatabaseHas('authcentral_identity_binding_logs',['user_id'=>$target->id,'actor_id'=>$reviewer->id,'method'=>'dual-proof-system-review']);
        $this->post($url,$data)->assertStatus(409);
    }

    public function test_identity_review_rejects_stale_access_provider_changes_expiry_and_disabled_decisions(): void
    {
        $remote = $this->provider();
        $reviewer = $this->user('System');
        $target = $this->user('Staff');
        $remote->table('users')->insert(['id'=>2222,'email'=>$target->email,'status'=>'active','email_verified_at'=>now()]);
        $id = $this->submitThroughCallback($target,2222);
        $url = route('settings.institutional-reconciliation.decide',$id);
        $data = ['token'=>'no-preview','decision'=>'approve','confirm'=>'1','reason'=>'Synthetic institutional verification','password'=>'Local-review-password'];
        $this->actingAs($reviewer)->get(route('settings.institutional-reconciliation.preview',$id))->assertOk();
        $data['token'] = session('identity_review_preview.token');
        config(['authentication.authcentral.identity_review_enabled'=>false]);
        $this->post($url,$data)->assertForbidden();
        config(['authentication.authcentral.identity_review_enabled'=>true]);
        $remote->table('users')->where('id',2222)->update(['status'=>'inactive']);
        $this->post($url,$data)->assertStatus(409);
        $remote->table('users')->where('id',2222)->update(['status'=>'active']);
        DB::table('authcentral_identity_reviews')->where('id',$id)->update(['expires_at'=>now()->subMinute()]);
        $this->post($url,$data)->assertStatus(409);
        DB::table('authcentral_identity_reviews')->where('id',$id)->update(['expires_at'=>now()->addMinutes(5)]);
        $target->givePermissionTo(Permission::firstOrCreate(['name'=>'Synthetic changed grant','guard_name'=>'web']));
        $this->post($url,$data)->assertStatus(409);
        $this->assertNull($target->fresh()->authcentral_user_id);
        $this->post($url,array_merge($data,['decision'=>'reject']))->assertRedirect();
        $this->assertDatabaseHas('authcentral_identity_reviews',['id'=>$id,'status'=>'rejected']);
        $this->assertDatabaseMissing('authcentral_identity_binding_logs',['user_id'=>$target->id]);
    }

    public function test_signin_gate_preserves_local_login_and_rejects_inflight_callback_without_provider_contact(): void
    {
        $this->provider();
        config(['authentication.authcentral.sso_signin_enabled'=>false, 'branding.theme_settings.show_regular_login'=>false]);
        $auth = app(\App\Services\AuthenticationService::class);
        $this->assertFalse($auth->ssoSignInEnabled());
        $this->assertTrue($auth->showLocalLogin());
        $user = $this->user('System');
        $mock = new \GuzzleHttp\Handler\MockHandler([
            new \GuzzleHttp\Psr7\Response(200, [], json_encode(['user'=>['id'=>7501,'email'=>$user->email,'status'=>'active']])),
        ]);
        $this->app->instance(\GuzzleHttp\Client::class,new \GuzzleHttp\Client(['handler'=>\GuzzleHttp\HandlerStack::create($mock)]));
        $this->get(route('authcentral.start'))->assertRedirect(route('login'))->assertSessionHasErrors('login');
        $state = str_repeat('a',64);
        $this->withSession(['authcentral_sso_state'=>['value'=>$state,'expires'=>now()->addMinutes(5)->timestamp]])
            ->get(route('auth.callback',['token'=>'synthetic-token','state'=>$state]))->assertRedirect(route('login'))->assertSessionMissing('authcentral_sso_state');
        $this->assertCount(1,$mock);
        $this->assertGuest();
        $this->post(route('regular.login'),['email'=>$user->email,'password'=>'Local-review-password'])->assertRedirect();
        $this->assertAuthenticatedAs($user);
        $this->assertTrue($user->fresh()->hasRole('System'));
    }

    public function test_regular_institution_never_activates_sso_and_does_not_query_provider(): void
    {
        config(['authentication.method'=>'regular','authentication.authcentral.sso_signin_enabled'=>false,
            'database.connections.authcentral'=>['driver'=>'invalid-test-driver']]);
        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('authorization:cutover-readiness',['--json'=>true]));
        $report = json_decode(\Illuminate\Support\Facades\Artisan::output(),true,512,JSON_THROW_ON_ERROR);
        $this->assertSame('not_applicable',$report['status']);
        config(['authentication.authcentral.sso_signin_enabled'=>true]);
        $this->assertFalse(app(\App\Services\AuthenticationService::class)->ssoSignInEnabled());
        $this->assertSame(1, \Illuminate\Support\Facades\Artisan::call('authorization:cutover-readiness',['--json'=>true]));
        $this->assertSame('blocked',json_decode(\Illuminate\Support\Facades\Artisan::output(),true)['status']);
    }

    public function test_cutover_readiness_is_read_only_conservative_and_does_not_approve_release(): void
    {
        $remote = $this->provider();
        config(['authentication.authcentral.sso_signin_enabled'=>false,'authentication.password_sync.enabled'=>false,
            'authentication.authcentral.registry_enabled'=>false,'app.url'=>'https://college.example.test',
            'branding.theme_settings.show_regular_login'=>true]);
        $admin = $this->user('System');
        $reviewer = $this->user('System');
        $before = DB::table('authcentral_identity_binding_logs')->count();
        $this->assertSame(1, \Illuminate\Support\Facades\Artisan::call('authorization:cutover-readiness',['--json'=>true]));
        $report = json_decode(\Illuminate\Support\Facades\Artisan::output(),true);
        $this->assertSame('blocked',$report['status']);
        $this->assertSame(2,$report['other_accounts_requiring_scope_review']);
        $this->assertSame($before,DB::table('authcentral_identity_binding_logs')->count());
        $this->assertStringNotContainsString($admin->email,\Illuminate\Support\Facades\Artisan::output());
        foreach ([$admin,$reviewer] as $n=>$user) {
            $externalId = 7502+$n;
            $remote->table('users')->insert(['id'=>$externalId,'email'=>$user->email,'status'=>'active','email_verified_at'=>now()->toIso8601String()]);
            app(AuthCentralIdentity::class)->bindVerified($user->id,$externalId);
        }
        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('authorization:cutover-readiness',['--json'=>true]));
        $report = json_decode(\Illuminate\Support\Facades\Artisan::output(),true);
        $this->assertSame('manual_acceptance_required',$report['status']);
        $this->assertSame(2,$report['verified_provider_bindings']);
        $this->assertFalse(app(\App\Services\AuthenticationService::class)->ssoSignInEnabled());
        $this->assertSame($before+2,DB::table('authcentral_identity_binding_logs')->count());
        config(['authentication.authcentral.api_url'=>'https://authcentral.example.test/api/user']);
        $this->assertSame(1, \Illuminate\Support\Facades\Artisan::call('authorization:cutover-readiness',['--json'=>true]));
        $report = json_decode(\Illuminate\Support\Facades\Artisan::output(),true);
        $this->assertFalse($report['checks']['secure_verified_identity_endpoint']);
        $this->assertNull($report['verified_provider_bindings']);
    }

    public function test_approved_sso_stage_can_start_only_in_authcentral_mode(): void
    {
        $this->provider();
        config(['authentication.authcentral.sso_signin_enabled'=>true]);
        $response = $this->get(route('authcentral.start'))->assertRedirect();
        $url = $response->headers->get('Location');
        $this->assertSame('authcentral.example.test',parse_url($url,PHP_URL_HOST));
        parse_str(parse_url($url,PHP_URL_QUERY),$params);
        $this->assertSame(64,strlen($params['state']));
        $response->assertSessionHas('authcentral_sso_state.value',$params['state']);
    }
}
