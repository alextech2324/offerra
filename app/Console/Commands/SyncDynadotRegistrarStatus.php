<?php

namespace App\Console\Commands;

use App\Services\DynadotRegistrarSync;
use Illuminate\Console\Command;

class SyncDynadotRegistrarStatus extends Command
{
    protected $signature = 'dynadot:sync-registrar-status';

    protected $description = 'Pull Dynadot hold / WHOIS verification flags onto live offers';

    public function handle(DynadotRegistrarSync $sync): int
    {
        $result = $sync->syncAllAccounts();
        $this->info('accounts='.$result['accounts'].' updated='.$result['updated'].' skipped='.$result['skipped']);

        return self::SUCCESS;
    }
}
