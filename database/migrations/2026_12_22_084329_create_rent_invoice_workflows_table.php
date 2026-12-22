<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('rent_invoice_workflows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lease_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('is_active')->default(false);
            $table->boolean('auto_post')->default(true);
            $table->decimal('amount', 10, 2)->nullable();
            $table->unsignedTinyInteger('issue_day')->default(1);
            $table->unsignedTinyInteger('due_day')->default(8);
            $table->unsignedTinyInteger('send_day')->default(6);
            $table->decimal('commission_percent', 5, 2)->nullable();
            $table->string('agent_name')->nullable();
            $table->timestamp('last_run_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('rent_invoice_workflows');
    }
};
