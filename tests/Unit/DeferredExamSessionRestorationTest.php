<?php

namespace Tests\Unit;

use App\Models\ExamSession;
use App\Services\Exams\DeferredExamSessionRestoration;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpKernel\Exception\HttpException;

class DeferredExamSessionRestorationTest extends TestCase
{
    private object $container;

    protected function setUp(): void
    {
        parent::setUp();
        $capsule = new Manager;
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $capsule->bootEloquent();
        $capsule->setAsGlobal();
        $this->container = $capsule->getContainer();
        $this->container->instance('db', $capsule->getDatabaseManager());
        $this->container->instance('log', new NullLogger);
        $this->setReviewer(true);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->container);
        Container::setInstance($this->container);
        $schema = $capsule->schema();
        $schema->create('exams', function (Blueprint $table) {
            $table->increments('id');
            $table->string('status');
            $table->integer('duration');
            $table->dateTime('start_date')->nullable();
            $table->integer('questions_per_session')->default(0);
            $table->dateTime('end_date')->nullable();
        });
        $schema->create('exam_sessions', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('exam_id');
            $table->integer('student_id');
            $table->dateTime('started_at');
            $table->dateTime('completed_at')->nullable();
            $table->integer('score')->nullable();
            $table->boolean('auto_submitted')->default(false);
            $table->boolean('is_restored')->default(false);
            $table->dateTime('restored_at')->nullable();
            $table->integer('extra_time_minutes')->default(0);
            $table->integer('resume_base_extra_minutes')->nullable();
            $table->dateTime('resume_deadline_at')->nullable();
            $table->dateTime('extra_time_added_at')->nullable();
            $table->integer('extra_time_added_by')->nullable();
            $table->timestamps();
        });
        $schema->create('exam_session_resume_requests', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('exam_session_id');
            $table->integer('requested_by');
            $table->integer('minutes');
            $table->text('reason');
            $table->dateTime('requested_at');
            $table->dateTime('activated_at')->nullable();
            $table->dateTime('deadline_at')->nullable();
            $table->dateTime('previous_completed_at')->nullable();
            $table->integer('previous_score')->nullable();
            $table->integer('previous_extra_time_minutes');
        });
        $schema->create('responses', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('exam_session_id');
            $table->integer('question_id');
            $table->string('selected_option');
        });
        $schema->create('exam_session_questions', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('exam_session_id');
            $table->integer('question_id');
        });
        $schema->create('exam_submission_receipts', function (Blueprint $table) {
            $table->increments('id');
            $table->string('reference')->unique();
            $table->integer('exam_session_id');
            $table->dateTime('submitted_at');
            $table->boolean('automatic');
            $table->integer('answer_revision');
            $table->integer('assigned_count');
            $table->integer('saved_count');
            $table->integer('score_at_submission');
            $table->integer('invalid_response_count');
            $table->text('saved_answers');
            $table->string('saved_hash');
            $table->dateTime('browser_confirmed_at')->nullable();
        });
        DB::table('exams')->insert([
            'id' => 1, 'status' => 'active', 'duration' => 100,
            'end_date' => now()->addHours(3),
        ]);
        DB::table('exam_sessions')->insert([
            'id' => 1, 'exam_id' => 1, 'student_id' => 5,
            'started_at' => now()->subHours(3), 'completed_at' => now()->subHour(),
            'score' => 1, 'auto_submitted' => true, 'extra_time_minutes' => 30,
        ]);
        DB::table('responses')->insert(['exam_session_id' => 1, 'question_id' => 10, 'selected_option' => '50']);
        DB::table('exam_session_questions')->insert(['exam_session_id' => 1, 'question_id' => 10]);
    }

    public function test_scheduler_finalizes_only_expired_started_sessions_and_is_idempotent(): void
    {
        DB::table('exams')->update(['start_date' => now()->subHours(4)]);
        $base = ['exam_id' => 1, 'student_id' => 5, 'started_at' => now()->subHours(2)];
        DB::table('exam_sessions')->insert($base + ['id' => 2]);
        DB::table('exam_sessions')->insert($base + ['id' => 3, 'extra_time_minutes' => 60]);
        DB::table('exam_sessions')->insert($base + ['id' => 4, 'resume_deadline_at' => now()->addMinutes(20)]);
        DB::table('exam_sessions')->insert($base + ['id' => 5]);
        (new DeferredExamSessionRestoration)->schedule(5, 40, 'Awaiting approved student restoration');
        $command = new \App\Console\Commands\UpdateExamStatuses;
        $command->setOutput(new \Illuminate\Console\OutputStyle(
            new \Symfony\Component\Console\Input\ArrayInput([]),
            new \Symfony\Component\Console\Output\BufferedOutput
        ));
        $this->assertSame(0, $command->handle());
        $submitted = ExamSession::findOrFail(2);
        $this->assertTrue($submitted->auto_submitted);
        $this->assertNotNull($submitted->completed_at);
        $this->assertSame(0, $submitted->score);
        foreach ([3, 4, 5] as $id) {
            $this->assertNull(ExamSession::findOrFail($id)->completed_at);
        }
        $this->assertSame(1, ExamSession::findOrFail(1)->score);
        $this->assertSame(0, $command->handle());
        $this->assertEquals($submitted->completed_at, $submitted->fresh()->completed_at);
        $this->assertSame('active', DB::table('exams')->value('status'));
    }

    private function setReviewer(bool $authorized): void
    {
        $this->container->instance('auth', new class($authorized)
        {
            public function __construct(private bool $authorized) {}

            public function user(): object
            {
                return new class($this->authorized)
                {
                    public int $id = 42;

                    public function __construct(private bool $authorized) {}

                    public function hasAnyRole(array $roles): bool
                    {
                        return $this->authorized && in_array('Super Admin', $roles, true);
                    }
                };
            }
        });
        Auth::clearResolvedInstance('auth');
    }

    public function test_restoration_waits_for_student_entry_and_preserves_answers(): void
    {
        $service = new DeferredExamSessionRestoration;
        $service->schedule(1, 40, 'Insufficient computers during examination');
        $waiting = ExamSession::findOrFail(1);
        $this->assertTrue($waiting->auto_submitted);
        $this->assertSame(1, $waiting->score);
        $this->assertSame(30, $waiting->extra_time_minutes);
        $this->assertNull($waiting->resume_deadline_at);
        $this->assertSame(1, DB::table('responses')->count());
        $this->assertSame(1, DB::table('exam_session_questions')->count());

        $this->assertTrue($service->activate(1, 5));
        $this->assertFalse($service->activate(1, 5));
        $resumed = ExamSession::findOrFail(1);
        $this->assertNull($resumed->completed_at);
        $this->assertFalse($resumed->auto_submitted);
        $this->assertNull($resumed->score);
        $this->assertTrue($resumed->is_restored);
        $this->assertEqualsWithDelta(40 * 60, now()->diffInSeconds($resumed->adjusted_completion_time), 3);
        $this->assertSame(1, DB::table('responses')->count());
        $this->assertSame('50', DB::table('responses')->value('selected_option'));
        $request = DB::table('exam_session_resume_requests')->first();
        $this->assertNotNull($request->activated_at);
        $this->assertSame(1, $request->previous_score);
        $this->assertSame(30, $request->previous_extra_time_minutes);
    }

    public function test_extra_time_added_after_resume_extends_exact_deadline(): void
    {
        $service = new DeferredExamSessionRestoration;
        $service->schedule(1, 40, 'Computer availability delayed resumption');
        $service->activate(1, 5);
        $session = ExamSession::findOrFail(1);
        $originalDeadline = $session->adjusted_completion_time;
        $session->update(['extra_time_minutes' => 5]);
        $this->assertEquals(5, $originalDeadline->diffInMinutes($session->fresh()->adjusted_completion_time));
    }

    public function test_restore_cannot_be_activated_for_another_student(): void
    {
        $service = new DeferredExamSessionRestoration;
        $service->schedule(1, 40, 'Authorized late examination restoration');
        try {
            $service->activate(1, 999);
            $this->fail('Another student activated the restoration');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
            $this->assertNull(DB::table('exam_session_resume_requests')->value('activated_at'));
        }
    }

    public function test_unapproved_reviewer_cannot_schedule_restoration(): void
    {
        $this->setReviewer(false);
        $this->expectException(HttpException::class);
        (new DeferredExamSessionRestoration)->schedule(1, 40, 'Unauthorized restoration attempt');
    }

    public function test_restoration_does_not_extend_past_absolute_exam_end(): void
    {
        DB::table('exams')->update(['end_date' => now()->addMinutes(10)]);
        $service = new DeferredExamSessionRestoration;
        $service->schedule(1, 40, 'Approved before examination closing time');
        $service->activate(1, 5);
        $session = ExamSession::findOrFail(1);
        $this->assertEquals($session->exam->end_date, $session->adjusted_completion_time);
    }

    public function test_duplicate_pending_restoration_is_rejected(): void
    {
        $service = new DeferredExamSessionRestoration;
        $service->schedule(1, 40, 'Approved first restoration request');
        $this->expectException(\DomainException::class);
        $service->schedule(1, 40, 'Duplicate restoration request');
    }
}
