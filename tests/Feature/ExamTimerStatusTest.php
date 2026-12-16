<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ExamTimerStatusTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        $this->travelTo(Carbon::parse('2026-12-16 09:00:00', config('app.timezone')));

        Schema::create('exams', function (Blueprint $table) {
            $table->increments('id');
            $table->string('status');
            $table->integer('duration');
            $table->dateTime('start_date')->nullable();
            $table->dateTime('end_date')->nullable();
            $table->timestamps();
        });
        Schema::create('exam_sessions', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('exam_id');
            $table->integer('student_id');
            $table->dateTime('started_at')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->boolean('auto_submitted')->default(false);
            $table->integer('extra_time_minutes')->default(0);
            $table->integer('resume_base_extra_minutes')->nullable();
            $table->dateTime('resume_deadline_at')->nullable();
            $table->timestamps();
        });
        DB::table('exams')->insert([
            'id' => 1, 'status' => 'active', 'duration' => 60,
            'start_date' => now()->subHours(2), 'end_date' => now()->addHours(2),
        ]);
        DB::table('exam_sessions')->insert([
            'id' => 1, 'exam_id' => 1, 'student_id' => 5,
            'started_at' => now()->subMinutes(45),
        ]);
    }

    private function timerStatus()
    {
        return $this->postJson('/api/exam-timer/status', ['exam_session_id' => 1]);
    }

    public function test_active_timer_fetches_status_with_two_read_only_examination_queries(): void
    {
        DB::enableQueryLog();
        $this->timerStatus()->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJson([
            'isActive' => true, 'endTimeIso' => now()->addMinutes(15)->toIso8601String(),
            'serverTimeIso' => now()->toIso8601String(), 'currentServerTime' => now()->toIso8601String(),
            'hasExtraTime' => false, 'extraTimeMinutes' => 0, 'remainingSeconds' => 900,
        ]);
        $queries = array_values(array_filter(DB::getQueryLog(), fn ($entry) => preg_match('/\b(exams|exam_sessions)\b/i', $entry['query'])));
        $this->assertCount(2, $queries);
        foreach ($queries as $query) {
            $this->assertStringStartsWith('select', strtolower($query['query']));
        }
    }

    public function test_extra_time_changes_the_server_deadline(): void
    {
        DB::table('exam_sessions')->where('id', 1)->update(['extra_time_minutes' => 10]);
        $this->timerStatus()->assertOk()->assertJson([
            'isActive' => true, 'remainingSeconds' => 1500, 'hasExtraTime' => true, 'extraTimeMinutes' => 10,
        ]);
    }

    public function test_restored_deadlines_keep_subsequent_extra_time_and_absolute_cutoff(): void
    {
        DB::table('exam_sessions')->where('id', 1)->update([
            'resume_deadline_at' => now()->addMinutes(5), 'resume_base_extra_minutes' => 10,
            'extra_time_minutes' => 20,
        ]);
        $this->timerStatus()->assertOk()->assertJson(['isActive' => true, 'remainingSeconds' => 900]);
        DB::table('exams')->where('id', 1)->update(['end_date' => now()->addMinutes(8)]);
        $this->timerStatus()->assertOk()->assertJson(['isActive' => true, 'remainingSeconds' => 480]);
    }

    public function test_expiry_check_does_not_write_exam_schedule_status_or_session(): void
    {
        DB::table('exams')->where('id', 1)->update(['end_date' => now()->subSecond()]);
        $this->timerStatus()->assertOk()->assertJson(['isActive' => false, 'remainingSeconds' => 0]);
        $this->assertSame('active', DB::table('exams')->where('id', 1)->value('status'));
        $this->assertNull(DB::table('exam_sessions')->where('id', 1)->value('completed_at'));
    }

    public function test_unknown_and_unstarted_sessions_are_not_reported_as_expired(): void
    {
        $this->postJson('/api/exam-timer/status', ['exam_session_id' => 999])->assertUnprocessable();
        $this->postJson('/api/exam-timer/status', ['exam_session_id' => 'invalid'])->assertUnprocessable();
        DB::table('exam_sessions')->where('id', 1)->update(['started_at' => null]);
        $this->timerStatus()->assertConflict()->assertJsonMissing(['isActive' => false]);
    }
}
