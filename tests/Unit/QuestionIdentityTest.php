<?php

namespace Tests\Unit;

use App\Services\Exams\QuestionIdentity;
use PHPUnit\Framework\TestCase;

class QuestionIdentityTest extends TestCase
{
    public function test_formatting_case_and_entities_do_not_create_distinct_questions(): void
    {
        $this->assertSame(QuestionIdentity::fromText('What is neonatal care?'), QuestionIdentity::fromText('<p> WHAT&nbsp;is <b>neonatal</b> care? </p>'));
    }

    public function test_different_questions_remain_distinct(): void
    {
        $this->assertNotSame(QuestionIdentity::fromText('What is neonatal care?'), QuestionIdentity::fromText('What is antenatal care?'));
    }
}
