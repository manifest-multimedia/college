<?php

namespace Tests\Feature;

use App\Models\Option;
use App\Models\Question;
use App\Services\Exams\QuestionBankQuality;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class QuestionBankQualityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'question_quality_tests', 'database.connections.question_quality_tests' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
        ]]);
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        Schema::create('question_sets', function (Blueprint $table) {
            $table->id();
        });
        Schema::create('exams', function (Blueprint $table) {
            $table->increments('id');
            $table->string('status')->default('upcoming');
            $table->dateTime('start_date')->nullable();
            $table->dateTime('end_date')->nullable();
        });
        Schema::create('exam_question_set', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('exam_id');
            $table->unsignedBigInteger('question_set_id');
        });
        Schema::create('exam_session_questions', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('question_id');
        });
        Schema::create('responses', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('question_id');
        });
        Schema::create('questions', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('exam_id')->nullable();
            $table->unsignedBigInteger('question_set_id')->nullable();
            $table->text('question_text');
            $table->timestamps();
        });
        Schema::create('options', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('question_id');
            $table->text('option_text');
            $table->boolean('is_correct');
            $table->timestamps();
        });
        DB::table('question_sets')->insert([['id' => 1], ['id' => 2]]);
        DB::table('exams')->insert(['id' => 1]);
    }

    public function test_duplicate_content_is_rejected_without_blocking_distinct_sets(): void
    {
        $first = Question::create(['question_set_id' => 1, 'question_text' => '<p>Which family planning method?</p>']);
        $this->expectException(ValidationException::class);
        try {
            Question::create(['question_set_id' => 1, 'question_text' => ' WHICH&nbsp;family planning method? ']);
        } finally {
            $this->assertSame(1, Question::count());
            $this->assertSame($first->id, Question::first()->id);
            $this->assertSame(2, Question::create(['question_set_id' => 2, 'question_text' => 'Which family planning method?'])->id);
        }
    }

    public function test_editing_into_an_existing_question_is_rejected(): void
    {
        $a = Question::create(['question_set_id' => 1, 'question_text' => 'Family planning question A?']);
        $b = Question::create(['question_set_id' => 1, 'question_text' => 'Family planning question B?']);
        try {
            $b->update(['question_text' => $a->question_text]);
            $this->fail('Duplicate editing succeeded');
        } catch (ValidationException $e) {
            $this->assertSame('Family planning question B?', $b->fresh()->question_text);
        }
    }

    public function test_preview_detects_existing_and_in_file_duplicates_and_conflicting_keys(): void
    {
        $old = Question::create(['question_set_id' => 1, 'question_text' => 'Cervical mucus near ovulation?']);
        Option::create(['question_id' => $old->id, 'option_text' => 'Clear', 'is_correct' => true]);
        Option::create(['question_id' => $old->id, 'option_text' => 'Dry', 'is_correct' => false]);

        $rows = [
            ['line' => 2, 'question_text' => '<p>CERVICAL mucus near ovulation?</p>', 'options' => [['text' => 'Clear'], ['text' => 'Dry']], 'correct_option' => 1],
            ['line' => 3, 'question_text' => 'Contraception question?', 'options' => [['text' => 'A'], ['text' => 'B']], 'correct_option' => 0],
            ['line' => 4, 'question_text' => 'CONTRACEPTION QUESTION?', 'options' => [['text' => 'A'], ['text' => 'B']], 'correct_option' => 0],
        ];
        $issues = QuestionBankQuality::importIssues(1, $rows);
        $this->assertCount(2, $issues);
        $this->assertStringContainsString('existing question #'.$old->id, $issues[0]);
        $this->assertStringContainsString('correct answer differs', $issues[0]);
        $this->assertStringContainsString('import line 3', $issues[1]);
    }

    public function test_legacy_duplicate_groups_report_conflicting_answer_keys_without_changing_data(): void
    {
        $a = Question::create(['question_set_id' => 1, 'question_text' => 'Cervical mucus near ovulation?']);
        $b = Question::withoutEvents(fn () => Question::create(['question_set_id' => 1, 'question_text' => '<p>CERVICAL MUCUS near ovulation?</p>']));
        foreach ([[$a, true], [$b, false]] as [$question, $firstCorrect]) {
            Option::create(['question_id' => $question->id, 'option_text' => 'Clear', 'is_correct' => $firstCorrect]);
            Option::create(['question_id' => $question->id, 'option_text' => 'Dry', 'is_correct' => ! $firstCorrect]);
        }
        $groups = QuestionBankQuality::duplicateGroups(1);
        $this->assertCount(1, $groups);
        $this->assertSame([$a->id, $b->id], $groups[0]['ids']);
        $this->assertTrue($groups[0]['answer_conflict']);
        $this->assertSame(2, Question::count());
    }
}
