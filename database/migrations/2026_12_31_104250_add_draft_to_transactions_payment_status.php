<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->alterPaymentStatusCheck([
            'draft',
            'unpaid',
            'paid',
        ]);
    }

    public function down(): void
    {
        $this->alterPaymentStatusCheck([
            'unpaid',
            'paid',
        ]);
    }

    /**
     * @param  list<string>  $statuses
     */
    private function alterPaymentStatusCheck(array $statuses): void
    {
        $driver = DB::connection()->getDriverName();
        $enumValues = "'".implode("', '", $statuses)."'";

        if ($driver === 'mysql' || $driver === 'mariadb') {
            DB::statement("ALTER TABLE transactions MODIFY COLUMN payment_status ENUM({$enumValues}) NOT NULL DEFAULT 'paid'");

            return;
        }

        if ($driver === 'pgsql') {
            DB::statement('
                ALTER TABLE transactions
                DROP CONSTRAINT IF EXISTS transactions_payment_status_check
            ');

            DB::statement("
                ALTER TABLE transactions
                ADD CONSTRAINT transactions_payment_status_check
                CHECK ((payment_status)::text = ANY ((ARRAY[{$enumValues}])::text[]))
            ");

            return;
        }

        if ($driver === 'sqlite') {
            Schema::table('transactions', function (Blueprint $table) {
                $table->string('payment_status', 20)->default('paid')->change();
            });
        }
    }
};
