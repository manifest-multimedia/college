<?php
namespace Tests\Unit;

use App\Models\ExamSession;
use App\Models\ExamSessionQuestion;
use App\Services\Exams\SessionQuestionAssignment;
use Illuminate\Support\Facades\DB;

class LegacyQuestionAssignmentTest extends SessionQuestionAssignmentTest
{
    public function test_existing_duplicate_content_is_preserved_without_new_duplicates(): void
    {
        foreach ([1,161] as $i => $id) DB::table('exam_session_questions')->insert(['exam_session_id'=>1,'question_id'=>$id,'display_order'=>$i+1]);
        DB::table('responses')->insert(['exam_session_id'=>1,'question_id'=>161,'option_id'=>42]);
        $service = new SessionQuestionAssignment;
        $this->assertSame(158, $service->ensure(ExamSession::findOrFail(1)));
        $this->assertSame(0, $service->ensure(ExamSession::findOrFail(1)));
        $this->assertSame(160, ExamSessionQuestion::count());
        $this->assertSame([1,161], ExamSessionQuestion::orderBy('display_order')->limit(2)->pluck('question_id')->all());
        $this->assertSame(42, DB::table('responses')->value('option_id'));
    }
}
