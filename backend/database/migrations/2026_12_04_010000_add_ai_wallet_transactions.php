<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_cost_balance_checkpoints', function (Blueprint $table): void {
            $table->string('kind', 24)->default('reconcile');
            $table->bigInteger('input_microusd')->nullable();
            $table->bigInteger('previous_balance_microusd')->nullable();
            $table->bigInteger('adjustment_microusd')->nullable();
        });
        Schema::table('ai_cost_charge_entries', fn (Blueprint $table) => $table->index(['organization_id', 'environment', 'id'], 'ai_charge_org_sequence'));
    }

    public function down(): void
    {
        if (DB::table('ai_cost_balance_checkpoints')->whereNotNull('input_microusd')->exists()) {
            throw new RuntimeException('Cannot remove recorded AI wallet audit history.');
        }
        Schema::table('ai_cost_balance_checkpoints', fn (Blueprint $table) => $table->dropColumn(['kind', 'input_microusd', 'previous_balance_microusd', 'adjustment_microusd']));
        Schema::table('ai_cost_charge_entries', fn (Blueprint $table) => $table->dropIndex('ai_charge_org_sequence'));
    }
};
