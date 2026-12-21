<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class AuthCentralCandidateInventoryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (! app()->environment('testing') || DB::getDefaultConnection() !== 'mysql'
            || ! preg_match('/^college_(?:test(?:_[a-z0-9_]+)?|acceptance_[a-z0-9_]+|authorization_ci(?:_[a-z0-9_]+)?)$/',
                DB::connection()->getDatabaseName())) {
            throw new \RuntimeException('Requires isolated authorization MySQL database.');
        }
        config(['authentication.method' => 'authcentral',
            'database.connections.authcentral' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('authcentral');
        DB::beginTransaction();
        DB::connection('authcentral')->statement(
            'CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, status TEXT, email_verified_at TEXT)'
        );
    }

    protected function tearDown(): void
    {
        if (DB::connection()->transactionLevel() > 0) {
            DB::rollBack();
        }
        DB::purge('authcentral');
        parent::tearDown();
    }

    private function collegeUser(string $email): User
    {
        return User::withoutEvents(fn () => User::factory()->create(['email' => $email]));
    }

    public function test_it_only_reports_aggregate_email_candidates_without_linking_or_writing(): void
    {
        $good = $this->collegeUser('good@example.test');
        $this->collegeUser('multiple@example.test');
        $this->collegeUser('unverified@example.test');
        $this->collegeUser('missing@example.test');

        $provider = DB::connection('authcentral')->table('users');
        foreach ([
            [1, 'good@example.test', 'active', now()],
            [2, 'multiple@example.test', 'active', now()],
            [3, 'MULTIPLE@example.test', 'active', now()],
            [4, 'unverified@example.test', 'active', null],
        ] as [$id, $email, $status, $verified]) {
            $provider->insert(['id' => $id, 'email' => $email, 'status' => $status,
                'email_verified_at' => $verified]);
        }

        $this->assertSame(0, Artisan::call('authorization:identity-candidates', ['--json' => true]));
        $result = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('manual_review_required', $result['status']);
        $this->assertSame(4, $result['local_accounts']);
        $this->assertSame(4, $result['provider_accounts']);
        $this->assertSame(1, $result['unique_active_verified_email_candidates']);
        $this->assertSame(2, $result['other_email_matches_needing_review']);
        $this->assertSame(1, $result['no_matching_provider_email']);
        $this->assertSame(0, $result['accounts_with_two_binding_fields']);
        $this->assertSame(0, $result['accounts_with_partial_binding']);
        $this->assertStringNotContainsString($good->email, Artisan::output());
        $this->assertNull($good->fresh()->authcentral_user_id);
        $this->assertDatabaseCount('authcentral_identity_binding_logs', 0);
    }

    public function test_missing_provider_connection_is_blocked_without_exposing_secrets(): void
    {
        $this->collegeUser('person@example.test');
        DB::purge('authcentral');
        config(['database.connections.authcentral' => [
            'driver' => 'sqlite', 'database' => '/nonexistent/private/provider-db.sqlite', 'prefix' => '',
        ]]);

        $this->assertSame(1, Artisan::call('authorization:identity-candidates', ['--json' => true]));
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('blocked', $report['status']);
        $this->assertStringNotContainsString('/nonexistent', Artisan::output());
        $this->assertStringNotContainsString('person@example.test', Artisan::output());
    }

    public function test_regular_institutions_are_not_scanned(): void
    {
        config(['authentication.method' => 'regular']);
        $this->assertSame(0, Artisan::call('authorization:identity-candidates', ['--json' => true]));
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('not_applicable', $report['status']);
    }
}
