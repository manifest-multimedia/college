<?php
namespace Tests\Feature;
use App\Exceptions\ExamUnavailable;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;
class ExamUnavailableTest extends TestCase
{
    public function createApplication() {
        $app = require dirname(__DIR__,2).'/bootstrap/app.php';
        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        return $app;
    }
    public function test_exam_conflict_is_friendly_and_private(): void
    {
        Route::get('/test-exam-unavailable', fn () => throw new ExamUnavailable());
        $this->get('/test-exam-unavailable')->assertStatus(409)->assertSee('Your examination is temporarily unavailable')->assertSee('Return to Examination Login')->assertDontSee('Insufficient unique')->assertSee('Error: 409 Conflict encountered')->assertHeader('Cache-Control', 'no-store, private');
        $this->getJson('/test-exam-unavailable')->assertStatus(409)->assertExactJson(['message'=>'Your examination is temporarily unavailable. Please notify your invigilator.']);
    }
}
