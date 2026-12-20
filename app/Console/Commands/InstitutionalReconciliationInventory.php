<?php

namespace App\Console\Commands;

use App\Services\Authorization\InstitutionalReconciliation;
use Illuminate\Console\Command;

final class InstitutionalReconciliationInventory extends Command
{
    protected $signature = 'authorization:inventory {--include-provider : Read only identity fields from the configured AuthCentral provider} {--json : Emit aggregate JSON without personal account data}';
    protected $description = 'Read-only institutional role, entitlement and identity inventory';

    public function handle(InstitutionalReconciliation $reconciliation): int
    {
        $inventory = $reconciliation->inventory((bool)$this->option('include-provider'));
        if ($this->option('json')) {
            $this->line(json_encode($inventory,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
            return self::SUCCESS;
        }
        $this->info($inventory['notice']);
        $this->line('Accounts inspected: '.$inventory['total_accounts']);
        $this->table(['Role state','Accounts'],collect($inventory['role_states'])->map(fn ($n,$key)=>[InstitutionalReconciliation::ROLE_LABELS[$key],$n])->values()->all());
        $this->table(['Identity state','Accounts'],collect($inventory['identity_states'])->map(fn ($n,$key)=>[InstitutionalReconciliation::IDENTITY_LABELS[$key],$n])->values()->all());
        return self::SUCCESS;
    }
}
