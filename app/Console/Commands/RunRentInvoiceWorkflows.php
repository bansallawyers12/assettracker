<?php

namespace App\Console\Commands;

use App\Services\RentInvoiceWorkflowRunner;
use Illuminate\Console\Command;

class RunRentInvoiceWorkflows extends Command
{
    protected $signature = 'invoices:run-rent-workflows';

    protected $description = 'Create, post, and email monthly rent invoices for active lease workflows';

    public function handle(RentInvoiceWorkflowRunner $runner): int
    {
        $result = $runner->run();

        $this->info(sprintf(
            'Created %d, posted %d, sent %d, skipped %d.',
            $result['created'],
            $result['posted'],
            $result['sent'],
            $result['skipped'],
        ));

        return self::SUCCESS;
    }
}
