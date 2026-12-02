<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Optional mixed-rate choice: income or expense GST.
     * Null keeps the older behaviour and follows the account type.
     */
    public function up(): void
    {
        if (Schema::hasColumn('invoice_lines', 'gst_treatment')) {
            return;
        }

        Schema::table('invoice_lines', function (Blueprint $table) {
            $table->string('gst_treatment', 20)->nullable()->after('gst_rate');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('invoice_lines', 'gst_treatment')) {
            return;
        }

        Schema::table('invoice_lines', function (Blueprint $table) {
            $table->dropColumn('gst_treatment');
        });
    }
};
