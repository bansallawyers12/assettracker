<?php

namespace App\Console\Commands;

use App\Services\PurchaseGstJournalMover;
use Illuminate\Console\Command;

class MovePurchaseGstToClearing extends Command
{
    protected $signature = 'journals:move-purchase-gst-to-clearing
                            {--dry-run : Count transaction GST lines on 1140 without writing}';

    protected $description = 'Move transaction purchase-GST journal lines from 1140 onto 2100 without rebuilding other lines';

    public function handle(PurchaseGstJournalMover $mover): int
    {
        if ((bool) $this->option('dry-run')) {
            $preview = $mover->preview();
            $this->info("Would move {$preview['lines']} journal line(s) on {$preview['transactions']} transaction(s).");

            return self::SUCCESS;
        }

        $result = $mover->move();
        $this->info("Moved {$result['moved_lines']} journal line(s). Marked {$result['transactions_marked']} transaction(s) so a later edit stays on 2100.");

        return self::SUCCESS;
    }
}
