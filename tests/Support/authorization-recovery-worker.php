<?php

// Test-only entrypoint. Separate process and connection; no shared PHPUnit transaction.
$root = dirname(__DIR__, 2);
$loader = require $root.'/vendor/autoload.php';
$loader->unregister();
spl_autoload_register(static function (string $class) use ($root): void {
    if (str_starts_with($class, 'App\\')) {
        $file = $root.'/app/'.str_replace('\\', '/', substr($class, 4)).'.php';
        if (is_file($file)) require $file;
    }
});
$loader->register();

define('LARAVEL_START', microtime(true));
$app = require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\Authorization\RoleRecovery;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

if (! $app->environment('testing') || DB::getDefaultConnection() !== 'mysql'
    || ! preg_match('/^college_(?:test(?:_[a-z0-9_]+)?|acceptance_[a-z0-9_]+|authorization_ci(?:_[a-z0-9_]+)?)$/', DB::connection()->getDatabaseName())) {
    fwrite(STDERR, "Refusing to run recovery worker outside isolated testing database.\n");
    exit(9);
}

[$script, $userId, $actorId, $ready, $go] = $argv;
file_put_contents($ready, 'ready');
$deadline = microtime(true) + 15;
while (! is_file($go) && microtime(true) < $deadline) usleep(5000);
if (! is_file($go)) exit(8);

try {
    app(RoleRecovery::class)->restore([(int) $userId], (int) $actorId, 'Approved concurrent recovery fixture');
    echo "RECOVERED\n";
    exit(0);
} catch (HttpException $e) {
    if ($e->getStatusCode() !== 409) throw $e;
    echo "CONFLICT\n";
    exit(2);
}
