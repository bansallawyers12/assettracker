<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bank_statement_entries', function (Blueprint $table) {
            $table->text('notes')->nullable()->after('description');
            $table->boolean('discuss_with_accountant')->default(false)->after('notes');
        });
    }

    public function down(): void
    {
        Schema::table('bank_statement_entries', function (Blueprint $table) {
            $table->dropColumn(['notes', 'discuss_with_accountant']);
        });
    }
};
