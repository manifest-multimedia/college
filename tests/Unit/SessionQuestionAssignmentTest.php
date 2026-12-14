<?php

namespace Tests\Unit;

use App\Models\Exam;
use App\Models\ExamSession;
use App\Models\ExamSessionQuestion;
use App\Services\Exams\SessionQuestionAssignment;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Database\Schema\Blueprint;
use PHPUnit\Framework\TestCase;

class SessionQuestionAssignmentTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $capsule = new Manager;
        $capsule->addConnection(['driver'=>'sqlite','database'=>':memory:']);
        $capsule->bootEloquent();
        $capsule->setAsGlobal();
        $container = $capsule->getContainer();
        $container->instance('db', $capsule->getDatabaseManager());
        $container->instance('log', new \Psr\Log\NullLogger);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);
        $schema = $capsule->schema();
        $schema->create('exams', function(Blueprint $t){$t->increments('id');$t->integer('questions_per_session');$t->integer('duration')->default(60);$t->string('status')->default('upcoming');$t->timestamp('start_date')->nullable();$t->timestamp('end_date')->nullable();});
        $schema->create('exam_sessions', function(Blueprint $t){$t->increments('id');$t->integer('exam_id');$t->integer('student_id')->default(1);$t->integer('extra_time_minutes')->default(0);$t->timestamp('started_at')->nullable();$t->timestamp('completed_at')->nullable();$t->boolean('auto_submitted')->default(false);$t->integer('score')->nullable();$t->timestamps();});
        $schema->create('questions', function(Blueprint $t){$t->increments('id');$t->integer('exam_id')->nullable();$t->integer('question_set_id')->nullable();$t->text('question_text');});
        $schema->create('options', function(Blueprint $t){$t->increments('id');$t->integer('question_id');$t->boolean('is_correct')->default(false);});
        $schema->create('question_sets', function(Blueprint $t){$t->increments('id');$t->softDeletes();});
        $schema->create('exam_question_set', function(Blueprint $t){$t->integer('exam_id');$t->integer('question_set_id');$t->integer('questions_to_pick')->nullable();$t->boolean('shuffle_questions')->default(false);$t->timestamps();});
        $schema->create('exam_session_questions', function(Blueprint $t){$t->increments('id');$t->integer('exam_session_id');$t->integer('question_id');$t->integer('display_order');$t->timestamps();$t->unique(['exam_session_id','question_id']);});
        $schema->create('responses', function(Blueprint $t){$t->increments('id');$t->integer('exam_session_id');$t->integer('question_id');$t->integer('option_id')->nullable();$t->integer('student_id')->default(1);$t->string('selected_option')->nullable();$t->timestamps();});
        DB::table('exams')->insert(['id'=>1,'questions_per_session'=>160]);
        DB::table('exam_sessions')->insert(['id'=>1,'exam_id'=>1]);
        foreach(range(1,160) as $i) DB::table('questions')->insert(['id'=>$i,'exam_id'=>1,'question_text'=>"Question $i"]);
        DB::table('questions')->insert(['id'=>161,'exam_id'=>1,'question_text'=>'<p> QUESTION 1 </p>']);
    }

    public function test_full_assignment_and_idempotent_refresh(): void
    {
        $service = new SessionQuestionAssignment;
        $session = ExamSession::findOrFail(1);
        $service->ensure($session);
        $service->ensure($session);
        $this->assertSame(160, ExamSessionQuestion::count());
        $this->assertFalse(ExamSessionQuestion::where('question_id',161)->exists());
    }

    public function test_partial_assignment_preserves_existing_rows(): void
    {
        foreach(range(1,84) as $i) DB::table('exam_session_questions')->insert(['id'=>$i,'exam_session_id'=>1,'question_id'=>$i,'display_order'=>$i]);
        DB::table('responses')->insert(['exam_session_id'=>1,'question_id'=>1,'option_id'=>42]);
        (new SessionQuestionAssignment)->ensure(ExamSession::findOrFail(1));
        $this->assertSame(42, DB::table('responses')->value('option_id'));
        $this->assertSame(160, ExamSessionQuestion::count());
        $this->assertSame(range(1,84), ExamSessionQuestion::where('id','<=',84)->orderBy('id')->pluck('question_id')->all());
    }

    public function test_insufficient_unique_questions_leaves_assignment_unchanged(): void
    {
        DB::table('questions')->where('id',160)->delete();
        DB::table('exam_session_questions')->insert(['exam_session_id'=>1,'question_id'=>1,'display_order'=>1]);
        try {
            (new SessionQuestionAssignment)->ensure(ExamSession::findOrFail(1));
            $this->fail('Expected assignment rejection');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
        $this->assertSame(1, ExamSessionQuestion::count());
    }

    public function test_completed_session_is_not_modified(): void
    {
        DB::table('exam_sessions')->update(['completed_at'=>'2026-12-14 10:00:00']);
        (new SessionQuestionAssignment)->ensure(ExamSession::findOrFail(1));
        $this->assertSame(0, ExamSessionQuestion::count());
    }

    public function test_restored_session_with_future_completion_receives_full_paper(): void
    {
        DB::table('exam_sessions')->update(['completed_at' => now()->addHour()->toDateTimeString(), 'auto_submitted' => false]);
        (new SessionQuestionAssignment)->ensure(ExamSession::findOrFail(1));
        $this->assertSame(160, ExamSessionQuestion::count());
    }

    public function test_auto_submitted_session_with_future_completion_is_not_modified(): void
    {
        DB::table('exam_sessions')->update(['completed_at' => now()->addHour()->toDateTimeString(), 'auto_submitted' => true]);
        (new SessionQuestionAssignment)->ensure(ExamSession::findOrFail(1));
        $this->assertSame(0, ExamSessionQuestion::count());
    }

    public function test_duplicate_content_across_sets_is_excluded_before_sampling(): void
    {
        DB::table('questions')->delete();
        DB::table('exams')->update(['questions_per_session'=>4]);
        foreach ([1,2] as $id) {
            DB::table('question_sets')->insert(['id'=>$id]);
            DB::table('exam_question_set')->insert(['exam_id'=>1,'question_set_id'=>$id,'questions_to_pick'=>2]);
        }
        foreach ([[1,1,'A'],[2,1,'B'],[3,2,'a'],[4,2,'C'],[5,2,'D']] as [$id,$set,$text]) {
            DB::table('questions')->insert(['id'=>$id,'question_set_id'=>$set,'question_text'=>$text]);
        }
        (new SessionQuestionAssignment)->ensure(ExamSession::findOrFail(1));
        $this->assertSame([1,2,4,5], ExamSessionQuestion::orderBy('question_id')->pluck('question_id')->all());
    }

    public function test_selection_reassigns_overlapping_content_to_satisfy_both_quotas(): void
    {
        DB::table('questions')->delete();
        DB::table('exams')->update(['questions_per_session'=>2]);
        foreach ([1,2] as $id) {
            DB::table('question_sets')->insert(['id'=>$id]);
            DB::table('exam_question_set')->insert(['exam_id'=>1,'question_set_id'=>$id,'questions_to_pick'=>1]);
        }
        foreach ([[1,1,'A'],[2,1,'B'],[3,2,'a']] as [$id,$set,$text]) {
            DB::table('questions')->insert(['id'=>$id,'question_set_id'=>$set,'question_text'=>$text]);
        }
        for ($i=0; $i<30; $i++) {
            $this->assertSame([2,3], Exam::findOrFail(1)->generateSessionQuestions(true)->pluck('id')->all());
        }
    }

    public function test_offline_sync_is_idempotent_and_rejects_conflicting_paper(): void
    {
        $service = new \App\Services\Exams\OfflineQuestionAssignment;
        $paper = array_map(fn ($id) => ['question_id'=>$id,'display_order'=>$id], range(1,160));
        $this->assertSame('created', $service->sync(1,$paper)['action']);
        $this->assertSame('unchanged', $service->sync(1,$paper)['action']);
        $paper[0]['question_id'] = 161;
        try {
            $service->sync(1,$paper);
            $this->fail('Expected conflict');
        } catch (\DomainException $e) {
            $this->assertSame(160, ExamSessionQuestion::count());
            $this->assertSame(1, ExamSessionQuestion::where('display_order',1)->value('question_id'));
        }
    }

    public function test_offline_duplicate_content_is_rejected_without_writes(): void
    {
        $paper = array_map(fn ($id) => ['question_id'=>$id,'display_order'=>$id], range(1,160));
        $paper[159]['question_id'] = 161;
        try {
            (new \App\Services\Exams\OfflineQuestionAssignment)->sync(1,$paper);
            $this->fail('Expected duplicate rejection');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('Duplicate question content', $e->getMessage());
            $this->assertSame(0, ExamSessionQuestion::count());
        }
    }

    public function test_publishing_readiness_counts_unique_questions_not_records(): void
    {
        $exam = Exam::findOrFail(1);
        $this->assertTrue($exam->hasSufficientUniqueQuestions());
        DB::table('questions')->where('id',160)->delete();
        $this->assertFalse($exam->hasSufficientUniqueQuestions());
    }

    public function test_readiness_report_identifies_duplicate_question_ids(): void
    {
        $report = Exam::findOrFail(1)->questionReadiness();
        $this->assertSame(161, $report['records']);
        $this->assertSame(160, $report['unique']);
        $this->assertSame(160, $report['selectable']);
        $this->assertSame([1,161], $report['duplicates']->first()->pluck('id')->all());
        $this->assertTrue($report['ready']);
    }

    public function test_integrity_report_flags_incomplete_duplicate_completed_paper_without_writes(): void
    {
        DB::table('exam_sessions')->update(['completed_at'=>'2020-01-01 10:00:00']);
        foreach ([1,161] as $i=>$id) DB::table('exam_session_questions')->insert(['exam_session_id'=>1,'question_id'=>$id,'display_order'=>$i+1]);
        $report = (new \App\Services\Exams\ExamIntegrityReport)->inspect(Exam::findOrFail(1));
        $this->assertSame(1,$report['affected']);
        $this->assertSame(1,$report['completed_affected']);
        $this->assertSame(158,$report['issues'][0]['deficit']);
        $this->assertSame(1,$report['issues'][0]['duplicates']);
        $this->assertSame(2,ExamSessionQuestion::count());
    }

    public function test_question_with_assignment_history_cannot_be_edited(): void
    {
        DB::table('exam_session_questions')->insert(['exam_session_id'=>1,'question_id'=>1,'display_order'=>1]);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        \App\Services\Exams\QuestionBankProtection::assertQuestionMutable(\App\Models\Question::findOrFail(1));
    }

    public function test_active_exam_question_cannot_be_edited_before_assignment(): void
    {
        DB::table('exams')->update(['status'=>'active']);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        \App\Services\Exams\QuestionBankProtection::assertQuestionMutable(\App\Models\Question::findOrFail(1));
    }

    public function test_answer_persistence_updates_without_duplicate_rows_and_rolls_back_invalid_batch(): void
    {
        DB::table('exam_sessions')->update(['started_at'=>now()]);
        (new SessionQuestionAssignment)->ensure(ExamSession::findOrFail(1));
        DB::table('options')->insert([['id'=>1,'question_id'=>1],['id'=>2,'question_id'=>1]]);
        $service = new \App\Services\Exams\SessionAnswerPersistence;
        $this->assertSame(1, $service->save(1, 1, [1=>1]));
        $this->assertSame(1, $service->save(1, 1, [1=>2]));
        $this->assertSame(1, DB::table('responses')->count());
        try {
            $service->save(1, 1, [1=>1, 2=>2]);
            $this->fail('Invalid batch accepted');
        } catch (\DomainException $e) {
            $this->assertSame('2', DB::table('responses')->value('selected_option'));
        }
    }

    public function test_answer_persistence_rejects_expired_session(): void
    {
        DB::table('exam_sessions')->update(['started_at'=>now()->subHours(2)]);
        $this->expectException(\DomainException::class);
        (new \App\Services\Exams\SessionAnswerPersistence)->save(1, 1, [1=>1]);
    }

    public function test_legacy_answer_metadata_is_saved_and_completed_session_rejects_new_writes(): void
    {
        DB::connection()->getSchemaBuilder()->table('options', function (Blueprint $table) {
            $table->string('option_text')->nullable();
        });
        DB::connection()->getSchemaBuilder()->table('responses', function (Blueprint $table) {
            $table->string('selected_option_text')->nullable();
        });
        DB::table('exam_sessions')->update(['started_at' => now()]);
        (new SessionQuestionAssignment)->ensure(ExamSession::findOrFail(1));
        DB::table('options')->insert(['id' => 11, 'question_id' => 1, 'option_text' => 'Synthetic correct answer']);
        $service = new \App\Services\Exams\SessionAnswerPersistence;
        $this->assertSame(1, $service->save(1, 1, [1 => 11], true));
        $this->assertSame(11, DB::table('responses')->value('option_id'));
        $this->assertSame('Synthetic correct answer', DB::table('responses')->value('selected_option_text'));
        DB::table('exam_sessions')->update(['completed_at' => now(), 'score' => 1]);
        DB::table('options')->insert(['id' => 12, 'question_id' => 2, 'option_text' => 'Late answer']);
        try {
            $service->save(1, 1, [2 => 12], true);
            $this->fail('Late answer unexpectedly saved');
        } catch (\DomainException $e) {
            $this->assertSame(1, DB::table('responses')->count());
            $this->assertSame(11, DB::table('responses')->value('option_id'));
        }
    }

    public function test_recovery_evidence_is_idempotent_and_does_not_change_responses(): void
    {
        DB::connection()->getSchemaBuilder()->create('exam_answer_recovery_requests', function (Blueprint $t) {
            $t->increments('id'); $t->integer('exam_session_id'); $t->integer('student_id');
            $t->string('fingerprint'); $t->text('answers'); $t->timestamp('received_at');
            $t->unique(['exam_session_id', 'fingerprint']);
        });
        DB::table('exam_sessions')->update(['started_at'=>now()]);
        (new SessionQuestionAssignment)->ensure(ExamSession::findOrFail(1));
        DB::table('options')->insert([['id'=>1,'question_id'=>1],['id'=>2,'question_id'=>1]]);
        (new \App\Services\Exams\SessionAnswerPersistence)->save(1, 1, [1=>1]);
        DB::table('exam_sessions')->update(['started_at'=>now()->subHours(2)]);
        $service = new \App\Services\Exams\AnswerRecoveryEvidence;
        $service->record(1, 1, [1=>2]);
        $service->record(1, 1, [1=>'2']);
        $this->assertSame(1, DB::table('exam_answer_recovery_requests')->count());
        $this->assertSame('1', DB::table('responses')->value('selected_option'));
    }
    private function prepareRecoveryDecision(bool $authorized = true): void
    {
        $container = Facade::getFacadeApplication();
        \Illuminate\Container\Container::setInstance($container);
        $container->instance('auth', new class($authorized) {
            public function __construct(private bool $authorized) {}
            public function user() {
                return new class($this->authorized) {
                    public int $id = 99;
                    public function __construct(private bool $authorized) {}
                    public function hasAnyRole($roles) { return $this->authorized; }
                };
            }
        });
        \Illuminate\Support\Facades\Auth::clearResolvedInstance('auth');
        $schema = DB::connection()->getSchemaBuilder();
        $schema->create('exam_answer_recovery_requests', function (Blueprint $t) {
            $t->increments('id'); $t->integer('exam_session_id'); $t->integer('student_id'); $t->text('answers');
        });
        $schema->create('exam_answer_recovery_decisions', function (Blueprint $t) {
            $t->increments('id'); $t->integer('request_id')->unique(); $t->integer('reviewer_id');
            $t->string('decision'); $t->text('reason'); $t->text('approved_answers');
            $t->integer('previous_score')->nullable(); $t->integer('new_score')->nullable(); $t->timestamp('decided_at');
        });
        DB::table('exam_sessions')->update(['started_at'=>now()->subHours(2)]);
        (new SessionQuestionAssignment)->ensure(ExamSession::findOrFail(1));
        DB::table('exam_sessions')->update(['completed_at'=>now()->subHour(),'score'=>0]);
        DB::table('options')->insert(['id'=>1,'question_id'=>1,'is_correct'=>true]);
        DB::table('exam_answer_recovery_requests')->insert(['id'=>1,'exam_session_id'=>1,'student_id'=>1,'answers'=>'{"1":1}']);
    }

    public function test_recovery_approval_recalculates_and_records_decision(): void
    {
        $this->prepareRecoveryDecision();
        (new \App\Services\Exams\AnswerRecoveryDecision)->decide(1,[1],'Verified incident',true);
        $this->assertSame(1, DB::table('exam_sessions')->value('score'));
        $this->assertSame('approved', DB::table('exam_answer_recovery_decisions')->value('decision'));
        $this->assertSame(99, DB::table('exam_answer_recovery_decisions')->value('reviewer_id'));
        $this->assertSame(1, DB::table('responses')->count());
        $this->expectException(\DomainException::class);
        (new \App\Services\Exams\AnswerRecoveryDecision)->decide(1,[1],'Repeated',true);
    }

    public function test_recovery_rejection_does_not_change_score(): void
    {
        $this->prepareRecoveryDecision();
        (new \App\Services\Exams\AnswerRecoveryDecision)->decide(1,[],'Insufficient evidence',false);
        $this->assertSame(0, DB::table('exam_sessions')->value('score'));
        $this->assertSame(0, DB::table('responses')->count());
        $this->assertSame('rejected', DB::table('exam_answer_recovery_decisions')->value('decision'));
    }

    public function test_recovery_invalid_selection_rolls_back(): void
    {
        $this->prepareRecoveryDecision();
        try {
            (new \App\Services\Exams\AnswerRecoveryDecision)->decide(1,[1,2],'Incident',true);
            $this->fail('Expected rejection');
        } catch (\DomainException $e) {
            $this->assertSame(0, DB::table('responses')->count());
            $this->assertSame(0, DB::table('exam_answer_recovery_decisions')->count());
        }
    }
    public function test_recovery_denies_unauthorized_reviewer(): void
    {
        $this->prepareRecoveryDecision(false);
        try {
            (new \App\Services\Exams\AnswerRecoveryDecision)->decide(1,[1],'Incident',true);
            $this->fail('Expected authorization failure');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
            $this->assertSame(0, DB::table('responses')->count());
            $this->assertSame(0, DB::table('exam_answer_recovery_decisions')->count());
        }
    }

    public function test_recovery_preserves_existing_answer(): void
    {
        $this->prepareRecoveryDecision();
        DB::table('responses')->insert(['exam_session_id'=>1,'question_id'=>1,'student_id'=>1,'selected_option'=>'2']);
        try {
            (new \App\Services\Exams\AnswerRecoveryDecision)->decide(1,[1],'Incident',true);
            $this->fail('Expected conflict rejection');
        } catch (\DomainException $e) {
            $this->assertSame('2', DB::table('responses')->value('selected_option'));
            $this->assertSame(0, DB::table('exam_answer_recovery_decisions')->count());
        }
    }
}
