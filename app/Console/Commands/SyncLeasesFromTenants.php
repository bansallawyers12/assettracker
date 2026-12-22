<?php

namespace App\Console\Commands;

use App\Services\TenantLeaseSync;
use Illuminate\Console\Command;

class SyncLeasesFromTenants extends Command
{
    protected $signature = 'leases:sync-from-tenants';

    protected $description = 'Create or update leases from tenant rent amount, frequency, move-in date, and expiry';

    public function handle(TenantLeaseSync $sync): int
    {
        $result = $sync->syncAll();

        $this->info(sprintf(
            'Created %d lease(s), updated %d, skipped %d.',
            $result['created'],
            $result['updated'],
            $result['skipped'],
        ));

        return self::SUCCESS;
    }
}
