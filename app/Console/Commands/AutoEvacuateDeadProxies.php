<?php

namespace App\Console\Commands;

use App\Services\ProxyAutoEvacuateService;
use Illuminate\Console\Command;

class AutoEvacuateDeadProxies extends Command
{
    protected $signature = 'proxy:auto-evacuate';

    protected $description = 'Якщо проксі down 10+ хв — три SSH-спроби раз на хвилину, потім евакуація оферів';

    public function handle(ProxyAutoEvacuateService $autoEvacuate): int
    {
        $stats = $autoEvacuate->tick();
        $this->info(
            'skipped='.$stats['skipped']
            .' waiting='.$stats['waiting']
            .' confirming='.$stats['confirming']
            .' recovered='.$stats['recovered']
            .' evacuated='.$stats['evacuated']
            .' blocked='.$stats['blocked']
        );

        return self::SUCCESS;
    }
}
