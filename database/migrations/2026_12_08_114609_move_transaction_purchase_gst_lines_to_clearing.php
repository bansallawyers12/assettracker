<?php

use App\Services\PurchaseGstJournalMover;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        app(PurchaseGstJournalMover::class)->move();
    }

    public function down(): void
    {
        // New purchase GST also debits 2100, so these lines cannot be split back onto 1140 safely.
    }
};
