<?php

namespace Tests\Feature;

use App\Services\Support\IncidentReporter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Tests\TestCase;

class SupportIncidentTest extends TestCase
{
    public function createApplication()
    {
        $app = require dirname(__DIR__, 2).'/bootstrap/app.php';
        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        return $app;
    }

    public function test_incident_is_sanitized_deferred_and_deduplicated(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        config(['support.incident_reporting' => true, 'support.email' => 'support@manifestghana.com', 'support.cooldown_seconds' => 900, 'support.from_address' => null, 'app.url' => 'https://synthetic.example']);
        Cache::shouldReceive('store')->with('file')->twice()->andReturnSelf();
        Cache::shouldReceive('add')->twice()->andReturn(true, false);
        Mail::shouldReceive('mailer')->with('support')->once()->andReturnSelf();
        Mail::shouldReceive('raw')->once()->andReturnUsing(function ($body, $callback) {
            $this->assertStringContainsString('synthetic.example', $body);
            $this->assertStringNotContainsString('SECRET-ANSWER', $body);
            $message = \Mockery::mock();
            $message->shouldReceive('to')->with('support@manifestghana.com')->once()->andReturnSelf();
            $message->shouldReceive('subject')->once()->andReturnSelf();
            $callback($message);
            return null;
        });
        $exception = new \RuntimeException('SECRET-ANSWER');
        $reporter = app(IncidentReporter::class);
        $reporter->report($exception);
        $this->assertNotEmpty(app('request')->attributes->get('support_incident_reference'));
        $reporter->report($exception);
        app(DeferredCallbackCollection::class)->invoke();
    }

    public function test_http_error_page_has_reference_and_no_exception_details(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        config(['app.debug' => false, 'support.incident_reporting' => true]);
        Cache::shouldReceive('store')->with('file')->once()->andReturnSelf();
        Cache::shouldReceive('add')->once()->andReturn(false);
        Mail::shouldReceive('mailer')->never();
        \Illuminate\Support\Facades\Route::get('/synthetic-support-error', function () {
            throw new \RuntimeException('SECRET-EXAM-ANSWER');
        });
        $this->get('/synthetic-support-error')->assertStatus(500)
            ->assertSee('Incident reference:')->assertSee('support@manifestghana.com')
            ->assertDontSee('SECRET-EXAM-ANSWER');
    }

    public function test_nonproduction_does_not_report(): void
    {
        $this->app->detectEnvironment(fn () => 'testing');
        Mail::shouldReceive('raw')->never();
        Cache::shouldReceive('store')->never();
        app(IncidentReporter::class)->report(new \RuntimeException('test'));
    }
}
