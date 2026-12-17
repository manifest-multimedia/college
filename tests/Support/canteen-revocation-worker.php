<?php
$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
use App\Models\User;
if (! $app->environment('testing') || DB::getDefaultConnection() !== 'mysql'
    || ! preg_match('/^college_authorization_ci(?:_[a-z0-9_]+)?$/', DB::connection()->getDatabaseName())) exit(9);
[, $id, $mode, $ready, $gate] = $argv;
touch($ready);
$deadline = microtime(true) + 15;
while (! is_file($gate) && microtime(true) < $deadline) usleep(5000);
if (! is_file($gate)) exit(8);
$user = User::findOrFail($id);
if ($mode === 'role-revoke') {
    $actor = User::findOrFail((int)$argv[5]);
    auth()->login($actor);
    $role = $user->roles()->firstOrFail();
    \Livewire\Livewire::test(\App\Livewire\Settings\RoleManagement::class)
        ->call('editRole', $role->id)->set('selectedPermissions', [])->call('saveRole');
    exit($role->fresh()->checkPermissionTo('canteen.access') ? 3 : 0);
}
if ($mode === 'revoke') {
    app(App\Services\Authorization\UserAccess::class)->update($user, [], [], null);
    exit(0);
}
$response = app(App\Http\Controllers\Api\Canteen\CanteenController::class)->login(
    Illuminate\Http\Request::create('/api/v1/canteen/login', 'POST', ['username'=>$user->email,'password'=>'password'])
);
echo $response->getStatusCode();
exit(in_array($response->getStatusCode(), [200,403], true) ? 0 : 1);
