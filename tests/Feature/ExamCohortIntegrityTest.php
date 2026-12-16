<?php

namespace Tests\Feature;

use App\Models\Exam;
use App\Models\User;
use App\Services\Exams\ExamCohortIntegrityReport;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ExamCohortIntegrityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default'=>'sqlite','database.connections.sqlite.database'=>':memory:', 'cache.default'=>'array','session.driver'=>'array']);
        DB::purge('sqlite');
        $this->travelTo(now()->setDate(2026,12,16)->setTime(12,0,0));
        Schema::create('exams', function (Blueprint $t) {
            $t->increments('id'); $t->integer('user_id'); $t->string('title'); $t->string('status');
            $t->integer('duration'); $t->integer('questions_per_session'); $t->dateTime('start_date')->nullable(); $t->dateTime('end_date')->nullable();
        });
        Schema::create('exam_sessions', function (Blueprint $t) {
            $t->increments('id'); $t->integer('exam_id'); $t->integer('student_id'); $t->dateTime('started_at')->nullable();
            $t->dateTime('completed_at')->nullable(); $t->integer('score')->nullable(); $t->boolean('auto_submitted')->default(false);
            $t->integer('extra_time_minutes')->default(0); $t->dateTime('resume_deadline_at')->nullable(); $t->integer('resume_base_extra_minutes')->nullable();
            $t->dateTime('last_activity')->nullable(); $t->string('session_token')->nullable(); $t->timestamps();
        });
        Schema::create('users', function (Blueprint $t) { $t->increments('id'); $t->string('name'); $t->string('email')->nullable(); });
        Schema::create('students', function (Blueprint $t) { $t->increments('id'); $t->integer('user_id')->nullable(); $t->string('student_id'); $t->string('email')->nullable(); });
        Schema::create('exam_session_questions', function (Blueprint $t) { $t->increments('id'); $t->integer('exam_session_id'); $t->integer('question_id'); $t->integer('display_order'); });
        Schema::create('responses', function (Blueprint $t) { $t->increments('id'); $t->integer('exam_session_id'); $t->integer('student_id'); $t->integer('question_id'); $t->string('selected_option')->nullable(); });
        Schema::create('options', function (Blueprint $t) { $t->increments('id'); $t->integer('question_id'); });
        Schema::create('exam_session_resume_requests', function (Blueprint $t) { $t->increments('id'); $t->integer('exam_session_id'); $t->dateTime('activated_at')->nullable(); });
        foreach (['2026_12_15_100000_create_exam_submission_receipts','2026_12_14_150000_create_exam_answer_recovery_requests','2026_12_14_150001_create_exam_answer_recovery_decisions'] as $migration) {
            (require database_path('migrations/'.$migration.'.php'))->up();
        }
        DB::table('exams')->insert([
            ['id'=>1,'user_id'=>90,'title'=>'Family Planning Audit','status'=>'active','duration'=>60,'questions_per_session'=>2,'start_date'=>now()->subHours(3),'end_date'=>now()->addHour()],
            ['id'=>2,'user_id'=>91,'title'=>'Other Exam','status'=>'active','duration'=>60,'questions_per_session'=>2,'start_date'=>now()->subHours(3),'end_date'=>now()->addHour()],
        ]);
        DB::table('users')->insert([['id'=>10,'name'=>'=Example Candidate'],['id'=>11,'name'=>'Other Candidate']]);
        DB::table('students')->insert(['user_id'=>10,'student_id'=>'+TEST-001']);
        DB::table('options')->insert([['id'=>1,'question_id'=>1],['id'=>2,'question_id'=>1],['id'=>3,'question_id'=>2],['id'=>4,'question_id'=>2]]);
    }

    private function seedSession(int $id, array $overrides = [], array $paper = [1,2]): void
    {
        DB::table('exam_sessions')->insert($overrides + ['id'=>$id,'exam_id'=>1,'student_id'=>10,'started_at'=>now()->subMinutes(10),'session_token'=>'do-not-export']);
        foreach ($paper as $i=>$question) DB::table('exam_session_questions')->insert(['exam_session_id'=>$id,'question_id'=>$question,'display_order'=>$i+1]);
    }

    private function answer(int $session, int $question, mixed $option, int $user = 10): void
    {
        DB::table('responses')->insert(['exam_session_id'=>$session,'student_id'=>$user,'question_id'=>$question,'selected_option'=>$option]);
    }

    private function receipt(int $session, array $answers, int $score, array $overrides = []): int
    {
        ksort($answers, SORT_NUMERIC);
        $snapshot = json_encode($answers, JSON_THROW_ON_ERROR);
        return DB::table('exam_submission_receipts')->insertGetId($overrides + [
            'reference'=>(string) \Illuminate\Support\Str::uuid(), 'exam_session_id'=>$session,
            'submitted_at'=>DB::table('exam_sessions')->where('id',$session)->value('completed_at'),
            'automatic'=>true,'answer_revision'=>1,'assigned_count'=>count($answers),'saved_count'=>count(array_filter($answers,fn($v)=>$v!==null)),
            'score_at_submission'=>$score,'saved_answers'=>$snapshot,'saved_hash'=>hash('sha256',$snapshot),'invalid_response_count'=>0,
        ]);
    }

    private function recovery(int $session, array $answers, ?string $decision = null, ?int $score = null): void
    {
        $id = DB::table('exam_answer_recovery_requests')->insertGetId(['exam_session_id'=>$session,'student_id'=>10,'answers'=>json_encode($answers),
            'fingerprint'=>hash('sha256',json_encode($answers)),'received_at'=>now()->subMinute()]);
        if ($decision) DB::table('exam_answer_recovery_decisions')->insert(['request_id'=>$id,'reviewer_id'=>90,'decision'=>$decision,'reason'=>'Test decision',
            'approved_answers'=>json_encode($decision==='approved'?$answers:[]),'previous_score'=>1,'new_score'=>$score,'decided_at'=>now()]);
    }

    private function report(string $filter = 'all', string $search = '', int $page = 1): array
    {
        return app(ExamCohortIntegrityReport::class)->inspect(Exam::withoutEvents(fn()=>Exam::findOrFail(1)), $filter, $search, $page);
    }

    public function test_deadline_states_distinguish_expired_restored_pending_and_historical_sessions(): void
    {
        $this->seedSession(1); $this->seedSession(2,['started_at'=>now()->subMinutes(61)]); $this->seedSession(3,['started_at'=>now()->subMinutes(63)]);
        $this->seedSession(4,['started_at'=>null],[]); $this->seedSession(5,['started_at'=>now()->subHours(2),'completed_at'=>now()->subHour(),'score'=>0]);
        DB::table('exam_session_resume_requests')->insert(['exam_session_id'=>5,'activated_at'=>null]);
        $this->seedSession(6,['started_at'=>now()->subMinutes(30),'completed_at'=>now()->addMinutes(10)]);
        $this->seedSession(7,['started_at'=>now()->subHours(2),'resume_deadline_at'=>now()->addMinutes(15)]);
        $this->seedSession(8,['completed_at'=>now()->subMinute(),'score'=>0]); $this->seedSession(9,['completed_at'=>now()->subMinute()]);
        $this->seedSession(99,['exam_id'=>2,'started_at'=>now()->subHours(3)]);
        $report = $this->report();
        $c = $report['counts'];
        $this->assertSame(9,$c['all']); $this->assertSame(3,$c['active']); $this->assertSame(2,$c['expired_open']);
        $this->assertSame(1,$c['overdue']); $this->assertSame(1,$c['restoration_waiting']); $this->assertSame(1,$c['not_started']);
        $this->assertSame(2,$c['submitted']); $this->assertSame(2,$c['unverified']); $this->assertSame(1,$c['unscored']);
        $this->assertSame([2,3],$this->report('expired_open')['sessions']->pluck('session_id')->all());
        $this->assertSame([3,9],$this->report('attention')['sessions']->pluck('session_id')->all());
    }

    public function test_120_reported_65_saved_is_discrepancy_and_low_count_alone_is_not_loss(): void
    {
        $paper = range(100,219); $snapshot = []; $this->seedSession(1,['completed_at'=>now()->subMinute(),'score'=>65],$paper);
        $this->seedSession(2,['completed_at'=>now()->subMinute(),'score'=>23],$paper);
        foreach ($paper as $i=>$question) {
            DB::table('options')->insert(['id'=>$question,'question_id'=>$question]);
            $snapshot[$question] = $i<65 ? $question : null;
            if ($i<65) $this->answer(1,$question,$question);
            if ($i<23) $this->answer(2,$question,$question);
        }
        $id = $this->receipt(1,$snapshot,65);
        DB::table('exam_submission_discrepancies')->insert(['receipt_id'=>$id,'client_hash'=>str_repeat('a',64),'client_answered_count'=>120,'different_count'=>55,'different_answers'=>'{}','received_at'=>now()]);
        $this->recovery(1,[165=>165]);
        $report = $this->report(); $rows = $report['sessions']->keyBy('session_id');
        $this->assertSame(65,$rows[1]['saved']); $this->assertSame(120,$rows[1]['browser_count']); $this->assertSame(55,$rows[1]['different_count']);
        $this->assertTrue($rows[1]['discrepancy']); $this->assertTrue($rows[1]['pending_recovery']); $this->assertFalse($rows[1]['drift']);
        $this->assertSame(23,$rows[2]['saved']); $this->assertTrue($rows[2]['low_completion']); $this->assertTrue($rows[2]['unverified']); $this->assertFalse($rows[2]['attention']);
        $this->assertSame([2],$this->report('low_completion')['sessions']->pluck('session_id')->all());
    }

    public function test_equal_answer_count_cannot_hide_a_changed_option_or_score(): void
    {
        $this->seedSession(1,['completed_at'=>now()->subMinutes(5),'score'=>0]); $this->answer(1,1,2);
        $this->receipt(1,[1=>1,2=>null],1,['browser_confirmed_at'=>now()->subMinutes(5)]);
        $row = $this->report('drift')['sessions']->first();
        $this->assertSame(1,$row['saved']); $this->assertSame(1,(int)$row['receipt_saved']);
        $this->assertSame(1,$row['answer_differences']); $this->assertTrue($row['score_changed']); $this->assertTrue($row['attention']);
        $this->assertFalse($row['invalid']); $this->assertFalse($row['unconfirmed']);
    }

    public function test_recorded_approved_addition_explains_drift_but_later_unrecorded_overwrite_does_not(): void
    {
        $this->seedSession(1,['completed_at'=>now()->subMinutes(5),'score'=>2]); $this->answer(1,1,1); $this->answer(1,2,3);
        $this->receipt(1,[1=>1,2=>null],1);
        $this->recovery(1,[2=>3],'approved',2);
        $row = $this->report()['sessions']->first();
        $this->assertSame(1,$row['explained_additions']); $this->assertSame(1,$row['approved_count']); $this->assertFalse($row['drift']);
        DB::table('responses')->where('question_id',2)->update(['selected_option'=>4]);
        $this->assertSame(1,$this->report('drift')['sessions']->first()['answer_differences']);
    }

    public function test_old_receipt_is_not_current_and_invalid_rows_are_flagged_without_double_counting(): void
    {
        $this->seedSession(1,['completed_at'=>now()->subMinutes(5),'score'=>1]);
        $old = $this->receipt(1,[1=>1,2=>null],1,['submitted_at'=>now()->subHour()]);
        DB::table('exam_submission_discrepancies')->insert(['receipt_id'=>$old,'client_hash'=>str_repeat('a',64),'client_answered_count'=>2,'different_count'=>1,'different_answers'=>'{}','received_at'=>now()]);
        $this->answer(1,1,1); $this->answer(1,1,2); $this->answer(1,2,1); $this->answer(1,2,3,11); $this->answer(1,3,3); $this->answer(1,2,'03');
        $row = $this->report('invalid')['sessions']->first();
        $this->assertSame(1,$row['saved']); $this->assertSame(5,$row['invalid_rows']); $this->assertNull($row['receipt']);
        $this->assertFalse($row['discrepancy']); $this->assertTrue($row['unverified']);
    }

    public function test_receipt_hash_and_duplicate_receipts_are_audited(): void
    {
        $this->seedSession(1,['completed_at'=>now()->subMinutes(5),'score'=>1]); $this->answer(1,1,1);
        $this->receipt(1,[1=>1,2=>null],1);
        $this->receipt(1,[1=>1,2=>null],1,['saved_hash'=>str_repeat('0',64)]);
        $row = $this->report('invalid')['sessions']->first();
        $this->assertTrue($row['bad_receipt']); $this->assertTrue($row['attention']);
    }

    public function test_scan_is_batched_read_only_and_pagination_and_search_keep_cohort_totals(): void
    {
        for($id=1;$id<=125;$id++) $this->seedSession($id);
        DB::enableQueryLog(); $report = $this->report('active','TEST-001',2); $queries = DB::getQueryLog(); DB::disableQueryLog();
        $this->assertSame(125,$report['counts']['all']); $this->assertSame(125,$report['sessions']->total());
        $this->assertSame(range(26,50),$report['sessions']->pluck('session_id')->all());
        $this->assertLessThan(40,count($queries));
        foreach ($queries as $query) $this->assertStringStartsWith('select',strtolower($query['query']));
    }

    public function test_export_authorizes_exam_and_escapes_spreadsheet_formulas_without_device_data(): void
    {
        $this->seedSession(1);
        $this->withoutMiddleware();
        $owner = new class extends User { public function hasAnyRole(...$roles): bool { return false; } };
        $owner->forceFill(['id'=>90]); $this->actingAs($owner);
        $this->get(route('exams.integrity.show',2))->assertForbidden();
        $this->get(route('exams.integrity.export',2))->assertForbidden();
        $csv = $this->get(route('exams.integrity.export',['examId'=>1,'filter'=>'active']));
        $csv->assertOk()->assertHeader('Cache-Control','no-store, private');
        $contents = $csv->streamedContent();
        $this->assertStringContainsString("'+TEST-001",$contents);
        $this->assertStringContainsString("'=Example Candidate",$contents);
        $this->assertStringNotContainsString('do-not-export',$contents);
    }

    public function test_authorized_page_renders_and_legacy_student_number_is_resolved(): void
    {
        DB::table('users')->where('id',11)->update(['email'=>'legacy@example.test']);
        DB::table('students')->insert(['user_id'=>null,'student_id'=>'LEGACY-001','email'=>'legacy@example.test']);
        $this->seedSession(1,['student_id'=>11]);
        $this->assertSame('LEGACY-001',$this->report('all','LEGACY-001')['sessions']->first()['student_number']);
        Blade::component(AuditTestLayout::class, 'dashboard.default');
        $this->withoutMiddleware();
        $owner = new class extends User { public function hasAnyRole(...$roles): bool { return false; } };
        $owner->forceFill(['id'=>90]); $this->actingAs($owner);
        $this->get(route('exams.integrity.show',1))->assertOk()
            ->assertSee('Family Planning Audit')->assertSee('LEGACY-001')->assertSee('Other Candidate')
            ->assertDontSee('do-not-export');
    }

    public function test_large_cohort_scans_full_saved_papers_in_bounded_read_only_batches(): void
    {
        $paper = range(100,219);
        DB::table('options')->insert(array_map(fn ($q) => ['id'=>$q,'question_id'=>$q],$paper));
        for ($id=1; $id<=500; $id++) {
            DB::table('exam_sessions')->insert(['id'=>$id,'exam_id'=>1,'student_id'=>10,'started_at'=>now()->subMinutes(10)]);
            DB::table('exam_session_questions')->insert(array_map(fn ($q) => ['exam_session_id'=>$id,'question_id'=>$q,'display_order'=>$q-99],$paper));
            DB::table('responses')->insert(array_map(fn ($q) => ['exam_session_id'=>$id,'student_id'=>10,'question_id'=>$q,'selected_option'=>$q],$paper));
        }
        DB::enableQueryLog(); $report = $this->report('active','',20); $queries = DB::getQueryLog(); DB::disableQueryLog();
        $this->assertSame(500,$report['counts']['all']);
        $this->assertSame(500,$report['counts']['active']);
        $this->assertSame(0,$report['counts']['invalid']);
        $this->assertSame(0,$report['counts']['attention']);
        $this->assertSame(range(476,500),$report['sessions']->pluck('session_id')->all());
        $this->assertSame([120],$report['sessions']->pluck('saved')->unique()->values()->all());
        $this->assertLessThan(120,count($queries));
        foreach ($queries as $query) $this->assertStringStartsWith('select',strtolower($query['query']));
    }
}

class AuditTestLayout extends \Illuminate\View\Component
{
    public function render()
    {
        return '<main>{{ $slot }}</main>';
    }
}
