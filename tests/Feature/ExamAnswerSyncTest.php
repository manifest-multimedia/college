<?php

namespace Tests\Feature;

use App\Services\Exams\ExamBrowserAccess;
use App\Services\Exams\RegisteredExamDeviceService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ExamAnswerSyncTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // An independent in-memory schema: never run these tests on an institution's DB.
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'session.driver' => 'array', 'cache.default' => 'array', 'app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        DB::purge('sqlite');
        Schema::create('exams', function (Blueprint $table) {
            $table->increments('id');
            $table->string('status');
            $table->string('password')->nullable();
            $table->string('slug')->nullable();
            $table->string('title')->nullable();
            $table->integer('duration');
            $table->integer('questions_per_session')->default(2);
            $table->dateTime('start_date')->nullable();
            $table->dateTime('end_date')->nullable();
            $table->string('device_access_mode')->nullable();
            $table->text('allowed_device_types')->nullable();
        });
        Schema::create('exam_sessions', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('exam_id');
            $table->integer('student_id');
            $table->dateTime('started_at');
            $table->dateTime('completed_at')->nullable();
            $table->integer('score')->nullable();
            $table->boolean('auto_submitted')->default(false);
            $table->integer('extra_time_minutes')->default(0);
            $table->string('session_token');
            $table->text('device_info')->nullable();
            $table->dateTime('last_activity')->nullable();
            $table->timestamps();
        });
        // Exercise the actual migration, not a hand-copied receipt schema.
        (require database_path('migrations/2026_12_15_090000_add_answer_sync_receipts_to_exam_sessions.php'))->up();
        (require database_path('migrations/2026_12_15_100000_create_exam_submission_receipts.php'))->up();
        (require database_path('migrations/2026_12_14_150000_create_exam_answer_recovery_requests.php'))->up();
        Schema::create('exam_session_resume_requests', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('exam_session_id');
            $table->dateTime('activated_at')->nullable();
        });
        Schema::create('exam_session_questions', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('exam_session_id');
            $table->integer('question_id');
            $table->integer('display_order');
        });
        Schema::create('exam_devices', function (Blueprint $table) {
            $table->increments('id');
            $table->string('public_id');
            $table->string('device_type');
            $table->string('status');
            $table->string('token_hash');
            $table->dateTime('last_seen_at')->nullable();
            $table->dateTime('revoked_at')->nullable();
            $table->timestamps();
        });
        Schema::create('options', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('question_id');
            $table->boolean('is_correct')->default(true);
            $table->string('option_text')->nullable();
        });
        Schema::create('questions', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('mark')->default(1);
            $table->integer('exam_id')->nullable();
            $table->string('question_text')->nullable();
        });
        Schema::create('responses', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('exam_session_id');
            $table->integer('student_id');
            $table->integer('question_id');
            $table->string('selected_option')->nullable();
            $table->timestamps();
            $table->unique(['exam_session_id', 'student_id', 'question_id']);
        });
        DB::table('exams')->insert(['id' => 1, 'status' => 'active', 'duration' => 60]);
        DB::table('exam_sessions')->insert([
            ['id' => 1, 'exam_id' => 1, 'student_id' => 10, 'started_at' => now()->subMinutes(5), 'session_token' => 'test-browser'],
            ['id' => 2, 'exam_id' => 1, 'student_id' => 11, 'started_at' => now()->subMinutes(5), 'session_token' => 'other-browser'],
        ]);
        DB::table('exam_session_questions')->insert([
            ['exam_session_id' => 1, 'question_id' => 1, 'display_order' => 1],
            ['exam_session_id' => 1, 'question_id' => 2, 'display_order' => 2],
        ]);
        DB::table('options')->insert([['id'=>1,'question_id'=>1], ['id'=>2,'question_id'=>1], ['id'=>3,'question_id'=>2]]);
        DB::table('options')->where('id', 2)->update(['is_correct'=>false]);
        DB::table('questions')->insert([['id'=>1], ['id'=>2]]);
    }

    private function grant(string $token = 'test-browser'): self
    {
        return $this->withSession([
            ExamBrowserAccess::GRANT => ['exam_id'=>1, 'student_id'=>100, 'user_id'=>10],
            'exam_session_token' => $token,
        ]);
    }

    private function sync(int $revision, array $answers, int $session = 1)
    {
        return $this->postJson(route('exam-sessions.answers', ['session'=>$session]), ['revision'=>$revision, 'answers'=>$answers]);
    }

    public function test_browser_grant_and_current_token_are_required(): void
    {
        $this->sync(1, [1=>1])->assertForbidden();
        $this->grant('old-browser')->sync(1, [1=>1])->assertForbidden();
        $this->grant()->sync(1, [1=>1], 2)->assertForbidden();
        $this->assertSame(0, DB::table('responses')->count());
    }

    public function test_registered_device_requirements_are_preserved(): void
    {
        DB::table('exams')->update(['device_access_mode'=>'registered_devices_only']);
        $this->withCredentials();
        $this->grant()->sync(1, [1=>1])->assertForbidden();
        $this->assertSame(0, DB::table('responses')->count());
        DB::table('exam_devices')->insert(['public_id'=>'lab-pc','device_type'=>'desktop','status'=>'active','token_hash'=>hash('sha256','approved-secret')]);
        $this->withCookie(RegisteredExamDeviceService::COOKIE, 'lab-pc.wrong-secret')->sync(1, [1=>1])->assertForbidden();
        $this->withCookie(RegisteredExamDeviceService::COOKIE, 'lab-pc.approved-secret')->sync(1, [1=>1])->assertOk()->assertJsonPath('saved_count', 1);
        DB::table('exam_devices')->update(['revoked_at'=>now()]);
        $this->sync(2, [1=>2])->assertForbidden();
        $this->assertSame('1', (string) DB::table('responses')->value('selected_option'));
    }

    public function test_normal_browser_saves_and_retries_a_lost_acknowledgement(): void
    {
        $this->grant()->sync(1, [1=>1])->assertOk()->assertJsonPath('revision', 1)->assertJsonPath('saved_count', 1);
        $this->sync(1, [1=>1])->assertOk()->assertJsonPath('saved_count', 1);
        $this->assertSame(1, DB::table('responses')->count());
        $this->sync(2, [1=>2, 2=>3])->assertOk()->assertJsonPath('saved_count', 2);
        $this->sync(1, [1=>1])->assertStatus(409);
        $this->sync(2, [1=>1])->assertStatus(409);
        $this->assertSame('2', (string) DB::table('responses')->where('question_id',1)->value('selected_option'));
        $this->sync(3, [1=>null])->assertOk()->assertJsonPath('saved_count', 1);
        $this->assertSame(1, DB::table('responses')->count());
    }

    public function test_invalid_batch_is_atomic_and_does_not_advance_revision(): void
    {
        $this->grant()->sync(1, ['01'=>1])->assertStatus(409);
        $this->grant()->sync(1, [1=>1, 2=>2])->assertStatus(409);
        $this->assertSame(0, DB::table('responses')->count());
        $this->assertSame(0, (int) DB::table('exam_sessions')->where('id',1)->value('answer_sync_revision'));
        $this->sync(1, [1=>1])->assertOk();
    }

    public function test_completed_or_expired_session_rejects_new_writes_but_can_acknowledge_committed_batch(): void
    {
        $this->grant()->sync(1, [1=>1])->assertOk();
        DB::table('exam_sessions')->where('id',1)->update(['started_at'=>now()->subHours(2)]);
        $this->sync(1, [1=>1])->assertOk();
        $this->sync(2, [1=>2])->assertStatus(409);
        DB::table('exam_sessions')->where('id',1)->update(['completed_at'=>now(), 'auto_submitted'=>true]);
        $this->sync(2, [1=>2])->assertStatus(409);
        $this->assertSame('1', (string) DB::table('responses')->value('selected_option'));
    }

    private function submit(int $revision, array $snapshot, array $changes = [], int $session = 1)
    {
        return $this->postJson(route('exam-sessions.submit', ['session'=>$session]), compact('revision', 'snapshot', 'changes'));
    }

    public function test_final_changes_score_and_receipt_commit_together_and_retry_returns_same_reference(): void
    {
        $this->grant()->sync(1, [1=>1])->assertOk();
        $result = $this->submit(1, [1=>1, 2=>3], [2=>3])->assertOk()->assertJsonPath('saved_count', 2)
            ->assertJsonPath('review_required', false)->assertJsonPath('revision', 2);
        $reference = $result->json('reference');
        $this->assertNotEmpty($reference);
        $session = DB::table('exam_sessions')->find(1);
        $this->assertNotNull($session->completed_at);
        $this->assertSame(2, (int) $session->score);
        $this->submit(1, [1=>1, 2=>3], [2=>3])->assertOk()->assertJsonPath('reference', $reference);
        $this->assertSame(1, DB::table('exam_submission_receipts')->count());
        $this->assertSame(2, DB::table('responses')->count());
    }

    public function test_snapshot_mismatch_rolls_back_pending_changes_and_does_not_submit(): void
    {
        $this->grant()->sync(1, [1=>1])->assertOk();
        $this->submit(1, [1=>2, 2=>3], [2=>3])->assertStatus(409);
        $session = DB::table('exam_sessions')->find(1);
        $this->assertNull($session->completed_at);
        $this->assertNull($session->score);
        $this->assertSame(1, (int) $session->answer_sync_revision);
        $this->assertSame(1, DB::table('responses')->count());
        $this->assertSame(0, DB::table('exam_submission_receipts')->count());
    }

    public function test_stale_revision_and_invalid_snapshot_are_rejected(): void
    {
        $this->grant()->sync(1, [1=>1])->assertOk();
        $this->submit(0, [1=>1, 2=>3], [2=>3])->assertStatus(409);
        $this->submit(1, [1=>1])->assertStatus(409);
        $this->submit(1, [1=>3, 2=>null])->assertStatus(409);
        $this->assertNull(DB::table('exam_sessions')->find(1)->completed_at);
    }

    public function test_deadline_scheduler_receipt_and_late_browser_discrepancy_are_idempotent(): void
    {
        $this->grant()->sync(1, [1=>1])->assertOk();
        DB::table('exam_sessions')->where('id', 1)->update(['started_at'=>now()->subHours(2)]);
        $service = app(\App\Services\Exams\ExamSubmission::class);
        $receipt = $service->expire(1);
        $this->assertNotNull($receipt);
        $this->assertSame($receipt->reference, $service->expire(1)->reference);
        // Same number of answers, different actual values (including a clear).
        $this->submit(1, [1=>null, 2=>3], [1=>null, 2=>3])->assertOk()
            ->assertJsonPath('reference', $receipt->reference)->assertJsonPath('saved_count', 1)
            ->assertJsonPath('client_count', 1)->assertJsonPath('different_count', 2)->assertJsonPath('review_required', true);
        $this->submit(1, [1=>null, 2=>3], [1=>null, 2=>3])->assertOk();
        $this->assertSame(1, DB::table('exam_submission_discrepancies')->count());
        $this->assertSame(1, DB::table('exam_answer_recovery_requests')->count());
        $this->assertSame([1=>null, 2=>3], json_decode(DB::table('exam_answer_recovery_requests')->value('answers'), true));
        $this->assertSame(1, DB::table('responses')->count());
        $this->assertSame(1, (int) DB::table('exam_sessions')->find(1)->score);
        $report = app(\App\Services\Exams\ExamSubmissionAuditReport::class)->inspect(\App\Models\Exam::findOrFail(1));
        $this->assertSame(1, $report['mismatched']);
        $this->assertSame(1, $report['unconfirmed']);
        $this->assertSame(1, $report['review_count']);
        $this->assertSame(2, (int) $report['issues']->first()->different_count);
    }

    public function test_family_planning_scenario_preserves_65_saved_answers_and_records_55_missing(): void
    {
        DB::table('exams')->update(['questions_per_session' => 120]);
        DB::table('exam_session_questions')->delete();
        $snapshot = [];
        for ($i = 1; $i <= 120; $i++) {
            $question = 1000 + $i;
            DB::table('questions')->insert(['id' => $question]);
            DB::table('options')->insert(['id' => $question, 'question_id' => $question]);
            DB::table('exam_session_questions')->insert(['exam_session_id' => 1, 'question_id' => $question, 'display_order' => $i]);
            $snapshot[$question] = $question;
        }
        $this->grant()->sync(1, array_slice($snapshot, 0, 65, true))->assertOk()->assertJsonPath('saved_count', 65);
        DB::table('exam_sessions')->where('id', 1)->update(['started_at' => now()->subHours(2)]);
        $receipt = app(\App\Services\Exams\ExamSubmission::class)->expire(1);
        $this->assertSame(65, (int) $receipt->saved_count);
        $this->submit(1, $snapshot)->assertOk()->assertJsonPath('saved_count', 65)
            ->assertJsonPath('client_count', 120)->assertJsonPath('different_count', 55)->assertJsonPath('review_required', true);
        $this->assertSame(65, DB::table('responses')->count());
        $this->assertSame(65, (int) DB::table('exam_sessions')->find(1)->score);
        $this->assertCount(55, json_decode(DB::table('exam_answer_recovery_requests')->value('answers'), true));
    }

    public function test_closed_exam_recovery_page_needs_grant_and_never_renders_the_paper(): void
    {
        $url = route('exam-sessions.recovery', ['session' => 1]);
        $this->get($url)->assertForbidden();
        $this->grant()->get($url)->assertConflict();
        DB::table('exam_sessions')->where('id', 1)->update(['started_at' => now()->subHours(2)]);
        $this->withSession([ExamBrowserAccess::GRANT => ['exam_id'=>1, 'student_id'=>100, 'user_id'=>10, 'recovery_only'=>true]])
            ->get($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('Examination response recovery')->assertDontSee('Questions Overview');
        $this->sync(1, [1=>1])->assertForbidden();
        $this->postJson(route('exam-sessions.submit', ['session'=>1]), ['revision'=>0,'snapshot'=>[1=>1,2=>null],'changes'=>[], 'automatic'=>true])
            ->assertOk()->assertJsonPath('review_required', true)->assertJsonPath('saved_count', 0);
        $this->assertSame(0, DB::table('responses')->count());
    }

    public function test_closed_exam_login_routes_existing_candidate_to_recovery_without_new_attempt(): void
    {
        Schema::create('students', function (Blueprint $table) {
            $table->increments('id');
            $table->string('student_id');
            $table->string('email');
        });
        Schema::create('users', function (Blueprint $table) {
            $table->increments('id');
            $table->string('email');
            $table->string('name');
        });
        DB::table('students')->insert(['id'=>100,'student_id'=>'TEST-001','email'=>'exam@example.test']);
        DB::table('users')->insert(['id'=>10,'email'=>'exam@example.test','name'=>'Test Candidate']);
        DB::table('exams')->update(['password'=>'test-exam-password','slug'=>'closed-test','status'=>'completed','end_date'=>now()->subMinute()]);
        DB::table('exam_sessions')->where('id', 1)->update(['started_at'=>now()->subHours(2)]);
        \Livewire\Livewire::test(\App\Livewire\ExamLogin::class)
            ->set('studentId', 'TEST-001')->set('examPassword', 'test-exam-password')->call('startExam')
            ->assertRedirect(route('exam-sessions.recovery', ['session'=>1]));
        $this->assertSame(2, DB::table('exam_sessions')->count());
        $this->assertTrue(session(ExamBrowserAccess::GRANT.'.recovery_only'));
        $this->assertSame(session('exam_session_token'), DB::table('exam_sessions')->where('id', 1)->value('session_token'));
    }

    public function test_preview_renders_the_v2_paper_without_live_submission_endpoints(): void
    {
        Schema::create('question_sets', function (Blueprint $table) { $table->increments('id'); $table->softDeletes(); });
        Schema::create('exam_question_set', function (Blueprint $table) {
            $table->integer('exam_id'); $table->integer('question_set_id');
            $table->integer('questions_to_pick')->nullable(); $table->boolean('shuffle_questions')->default(false); $table->timestamps();
        });
        Schema::create('question_attachments', function (Blueprint $table) {
            $table->increments('id'); $table->integer('question_id'); $table->integer('display_order');
        });
        DB::table('exams')->update(['title'=>'Preview test']);
        DB::table('questions')->where('id', 1)->update(['exam_id'=>1,'question_text'=>'What is the first test question?']);
        DB::table('questions')->where('id', 2)->update(['exam_id'=>1,'question_text'=>'What is the second test question?']);
        DB::table('options')->update(['option_text'=>'Test option']);
        $user = new \App\Models\User;
        $user->forceFill(['id'=>10,'name'=>'Preview Tester']);
        $this->actingAs($user);
        \Livewire\Livewire::test(\App\Livewire\ExamPreview::class, ['exam'=>\App\Models\Exam::findOrFail(1),'theme'=>'default'])
            ->assertOk()->assertSee('Preview Mode')->assertSee('What is the first test question?')->assertSee('Test option');
        $this->assertSame(0, DB::table('responses')->count());
    }

    public function test_recovery_only_grant_cannot_modify_or_finish_a_reopened_exam(): void
    {
        $this->grant()->withSession([ExamBrowserAccess::GRANT => ['exam_id'=>1, 'student_id'=>100, 'user_id'=>10, 'recovery_only'=>true]]);
        $this->sync(1, [1=>1])->assertForbidden();
        $this->submit(0, [1=>1,2=>null], [1=>1])->assertStatus(409);
        $this->assertNull(DB::table('exam_sessions')->find(1)->completed_at);
        $this->assertSame(0, DB::table('responses')->count());
    }

    public function test_legacy_api_cannot_overwrite_an_existing_submission_receipt(): void
    {
        $this->grant()->sync(1, [1=>1])->assertOk();
        DB::table('exam_sessions')->where('id', 1)->update(['started_at' => now()->subHours(2)]);
        $receipt = app(\App\Services\Exams\ExamSubmission::class)->expire(1);
        $this->postJson('/api/exam/submit', ['exam_session_id'=>1])->assertForbidden();
        $user = new \App\Models\User;
        $user->forceFill(['id'=>10]);
        $this->actingAs($user);
        $this->travel(10)->minutes();
        $this->postJson('/api/exam/submit', ['exam_session_id'=>1])->assertOk()->assertJsonPath('reference', $receipt->reference);
        $this->assertSame($receipt->submitted_at, DB::table('exam_sessions')->where('id', 1)->value('completed_at'));
        $this->assertSame(1, DB::table('exam_submission_receipts')->count());
    }

    public function test_historical_submission_is_not_given_a_fabricated_receipt(): void
    {
        $this->grant()->sync(1, [1=>1])->assertOk();
        DB::table('exam_sessions')->where('id', 1)->update(['started_at'=>now()->subHours(2), 'completed_at'=>now()->subHour(), 'auto_submitted'=>true, 'score'=>1]);
        $this->submit(1, [1=>1, 2=>3], [2=>3])->assertStatus(409)->assertJsonPath('recovery_recorded', true);
        $this->assertSame(0, DB::table('exam_submission_receipts')->count());
        $this->assertSame(1, DB::table('exam_answer_recovery_requests')->count());
        $this->assertSame(1, (int) DB::table('exam_sessions')->find(1)->score);
        $report = app(\App\Services\Exams\ExamSubmissionAuditReport::class)->inspect(\App\Models\Exam::findOrFail(1));
        $this->assertSame(1, $report['unverified']);
    }

    public function test_submission_requires_exam_grant_and_current_device_token(): void
    {
        $this->submit(0, [1=>1, 2=>null], [1=>1])->assertForbidden();
        $this->grant('wrong')->submit(0, [1=>1, 2=>null], [1=>1])->assertForbidden();
        $this->grant()->submit(0, [1=>1, 2=>null], [1=>1], 2)->assertForbidden();
        $this->assertSame(0, DB::table('exam_submission_receipts')->count());
    }

    public function test_early_browser_timer_cannot_automatically_submit_before_server_deadline(): void
    {
        $this->grant()->postJson(route('exam-sessions.submit', ['session'=>1]), [
            'revision'=>0, 'automatic'=>true, 'snapshot'=>[1=>1, 2=>null], 'changes'=>[1=>1],
        ])->assertStatus(409)->assertJsonPath('code', 'exam_not_expired');
        $this->assertNull(DB::table('exam_sessions')->find(1)->completed_at);
        $this->assertSame(0, DB::table('responses')->count());
        $this->assertSame(0, DB::table('exam_submission_receipts')->count());
    }

    public function test_grading_failure_rolls_back_final_writes_and_receipt(): void
    {
        $this->instance(\App\Services\ResultsService::class, new class extends \App\Services\ResultsService {
            public function calculateOnlineExamScore(\App\Models\ExamSession $session, ?int $questionsPerSession = null, ?\Illuminate\Support\Collection $responses = null): array
            {
                throw new \RuntimeException('Simulated scoring failure');
            }
        });
        $this->grant()->submit(0, [1=>1, 2=>null], [1=>1])->assertStatus(500);
        $this->assertSame(0, DB::table('responses')->count());
        $this->assertSame(0, DB::table('exam_submission_receipts')->count());
        $this->assertNull(DB::table('exam_sessions')->find(1)->completed_at);
    }
}
