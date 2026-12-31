<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bank_reconciliation_rules', function (Blueprint $table) {
            $table->string('rule_type', 20)->default('coding')->after('name');
            $table->string('direction', 10)->default('any')->after('match_text');
            $table->string('payee_match_text')->nullable()->after('direction');
            $table->string('reference_match_text')->nullable()->after('payee_match_text');
            $table->string('match_mode', 10)->default('all')->after('reference_match_text');
            $table->decimal('amount_equals', 15, 2)->nullable()->after('match_mode');
            $table->decimal('amount_min', 15, 2)->nullable()->after('amount_equals');
            $table->decimal('amount_max', 15, 2)->nullable()->after('amount_min');
            $table->foreignId('counterpart_bank_account_id')->nullable()->after('bank_account_id')->constrained('bank_accounts')->nullOnDelete();
            $table->unsignedInteger('sort_order')->default(0)->after('is_active');

            $table->index(['business_entity_id', 'sort_order']);
        });

        $entityIds = DB::table('bank_reconciliation_rules')
            ->distinct()
            ->pluck('business_entity_id');

        foreach ($entityIds as $entityId) {
            $rules = DB::table('bank_reconciliation_rules')
                ->where('business_entity_id', $entityId)
                ->orderByRaw('bank_account_id is null')
                ->orderByRaw('length(match_text) desc')
                ->orderBy('id')
                ->get(['id']);

            foreach ($rules as $index => $rule) {
                DB::table('bank_reconciliation_rules')
                    ->where('id', $rule->id)
                    ->update(['sort_order' => $index + 1]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('bank_reconciliation_rules', function (Blueprint $table) {
            $table->dropIndex(['business_entity_id', 'sort_order']);
            $table->dropConstrainedForeignId('counterpart_bank_account_id');
            $table->dropColumn([
                'rule_type',
                'direction',
                'payee_match_text',
                'reference_match_text',
                'match_mode',
                'amount_equals',
                'amount_min',
                'amount_max',
                'sort_order',
            ]);
        });
    }
};
