<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_statement_last_codings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_entity_id')->constrained()->cascadeOnDelete();
            $table->foreignId('bank_account_id')->constrained()->cascadeOnDelete();
            $table->string('description_key', 191);
            $table->string('transaction_type', 100)->nullable();
            $table->foreignId('chart_account_id')->nullable()->constrained('chart_of_accounts')->nullOnDelete();
            $table->foreignId('asset_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(
                ['business_entity_id', 'bank_account_id', 'description_key'],
                'bank_statement_last_codings_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_statement_last_codings');
    }
};
