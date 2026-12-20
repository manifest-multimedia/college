<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class SyncCollegeRolesToAuthCentral extends Command
{
    protected $signature = 'authcentral:sync-college-roles {--dry-run : Report the College360 role sets without changing AuthCentral}';
    protected $description = 'Inspect local role sets; AuthCentral global role writes are disabled';

    public function handle(): int
    {
        if (! $this->option('dry-run')) {
            $this->error('Global AuthCentral role assignment writes are disabled. Use --dry-run for local inspection.');
            return self::FAILURE;
        }
        $processed = 0;
        User::query()->with('roles')->orderBy('id')->chunkById(100, function ($users) use (&$processed): void {
            foreach ($users as $user) {
                $processed++;
                $this->line("{$user->id}: ".($user->getRoleNames()->implode(', ') ?: '[no College360 roles]'));
            }
        });
        $this->info("Dry run complete. {$processed} College360 user role sets inspected; AuthCentral was not changed.");
        return self::SUCCESS;
    }
}
