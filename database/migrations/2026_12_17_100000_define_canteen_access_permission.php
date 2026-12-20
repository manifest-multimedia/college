<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;

return new class extends Migration
{
    public function up(): void
    {
        // Define only: institutions must explicitly approve attendant grants.
        Permission::withoutEvents(fn () => Permission::findOrCreate('canteen.access', 'web'));
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Preserve approved assignments on rollback.
    }
};
