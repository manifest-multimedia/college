<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Option extends Model
{
    protected static function booted(): void
    {
        $guard = function ($record) {
            foreach (array_unique(array_filter([$record->question_id, $record->getOriginal('question_id')])) as $id) {
                \App\Services\Exams\QuestionBankProtection::assertQuestionMutable(Question::findOrFail($id));
            }
        };
        static::saving($guard);
        static::deleting($guard);
    }

    protected $fillable = ['question_id', 'option_text', 'is_correct'];

    /**
     * Question to which this option belongs.
     */
    public function question()
    {
        return $this->belongsTo(Question::class);
    }
}
