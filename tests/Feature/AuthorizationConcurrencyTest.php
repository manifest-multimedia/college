<?php

namespace Tests\Feature;

use App\Models\Student;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class AuthorizationConcurrencyTest extends TestCase
{
    public function createApplication()
    {
        $app = require dirname(__DIR__, 2).'/bootstrap/app.php';
        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        return $app;
    }

    public function test_two_simultaneous_recovery_attempts_commit_exactly_once(): void
    {
        // No outer transaction here: separate child processes must see the same fixture.
        if (! app()->environment('testing') || DB::getDefaultConnection() !== 'mysql'
            || ! preg_match('/^college_(?:test(?:_[a-z0-9_]+)?|acceptance_[a-z0-9_]+|authorization_ci(?:_[a-z0-9_]+)?)$/', DB::connection()->getDatabaseName())) {
            throw new \RuntimeException('Concurrency test requires an isolated MySQL test database.');
        }
        $target = User::factory()->create();
        $actor = User::factory()->create();
        $student = null;
        $processes = [];
        $directory = sys_get_temp_dir().'/college_recovery_'.bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        try {
            Role::firstOrCreate(['name' => 'Student', 'guard_name' => 'web']);
            $actor->assignRole(Role::firstOrCreate(['name'=>'System','guard_name'=>'web']));
            $student = Student::withoutEvents(fn () => Student::create([
                'student_id' => 'SYNTH/CONCURRENCY/'.bin2hex(random_bytes(6)),
                'first_name' => 'Concurrent', 'last_name' => 'Fixture',
                'user_id' => $target->id, 'email'=>$target->email, 'status' => 'active',
            ]));

            $gate = $directory.'/start';
            for ($i = 0; $i < 2; $i++) {
                $ready = $directory.'/ready'.$i;
                $processes[$i] = new Process([
                    PHP_BINARY, base_path('tests/Support/authorization-recovery-worker.php'),
                    (string) $target->id, (string) $actor->id, $ready, $gate,
                ], base_path());
                $processes[$i]->setTimeout(30);
                $processes[$i]->start();
            }
            $deadline = microtime(true) + 15;
            while ((! is_file($directory.'/ready0') || ! is_file($directory.'/ready1')) && microtime(true) < $deadline) usleep(10000);
            $this->assertFileExists($directory.'/ready0');
            $this->assertFileExists($directory.'/ready1');
            touch($gate);
            foreach ($processes as $process) $process->wait();
            $results = array_map(fn (Process $process) => $process->getExitCode(), $processes);
            sort($results);
            $this->assertSame([0, 2], $results, implode("\n", array_map(fn (Process $p) => $p->getOutput().$p->getErrorOutput(), $processes)));
            $this->assertSame(1, DB::table('model_has_roles')->where('model_id', $target->id)->where('model_type', User::class)->count());
            $this->assertTrue($target->fresh()->hasRole('Student'));
            $this->assertSame(1, DB::table('authorization_change_logs')->where('user_id', $target->id)->where('actor_id', $actor->id)->count());
        } finally {
            foreach ($processes as $process) if ($process->isRunning()) $process->stop(1);
            foreach (glob($directory.'/*') ?: [] as $path) @unlink($path);
            @rmdir($directory);
            DB::table('authorization_change_logs')->where('user_id', $target->id)->delete();
            DB::table('model_has_permissions')->where('model_id', $target->id)->where('model_type', User::class)->delete();
            DB::table('model_has_roles')->whereIn('model_id', [$target->id,$actor->id])->where('model_type', User::class)->delete();
            if ($student) DB::table('students')->where('id', $student->id)->delete();
            DB::table('users')->whereIn('id', [$target->id, $actor->id])->delete();
        }
    }
}
