<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_statement_entry_document', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bank_statement_entry_id')->constrained('bank_statement_entries')->cascadeOnDelete();
            $table->foreignId('document_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['bank_statement_entry_id', 'document_id'], 'statement_entry_document_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_statement_entry_document');
    }
};
