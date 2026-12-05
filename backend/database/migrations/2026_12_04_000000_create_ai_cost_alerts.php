<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_cost_charge_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('ai_usage_record_id')->constrained()->restrictOnDelete();
            $table->string('environment', 64);
            $table->unsignedInteger('reservation_version');
            $table->string('feature', 64);
            $table->string('model', 200);
            $table->unsignedBigInteger('cost_microusd');
            $table->boolean('measured');
            $table->timestamp('occurred_at');
            $table->unique(['ai_usage_record_id', 'reservation_version'], 'ai_charge_execution_unique');
            $table->index(['organization_id', 'environment', 'occurred_at'], 'ai_charge_org_time');
        });
        Schema::create('ai_cost_alert_settings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->string('environment', 64);
            $table->foreignId('actor_user_id')->constrained('users')->restrictOnDelete();
            $table->boolean('enabled')->default(false);
            $table->unsignedBigInteger('spike_min_microusd')->default(1000000);
            $table->unsignedTinyInteger('spike_multiplier')->default(3);
            $table->unsignedBigInteger('low_balance_microusd')->default(5000000);
            $table->unsignedBigInteger('critical_balance_microusd')->default(2000000);
            $table->timestamp('enabled_at')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->string('last_error', 64)->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'environment'], 'ai_cost_alert_setting_org');
        });
        Schema::create('ai_cost_balance_checkpoints', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->string('environment', 64);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->uuid('request_key');
            $table->bigInteger('balance_microusd');
            $table->unsignedBigInteger('ledger_total_microusd');
            $table->unsignedBigInteger('last_ledger_id');
            $table->text('note')->nullable();
            $table->timestamp('recorded_at');
            $table->unique(['organization_id', 'environment', 'request_key'], 'ai_balance_request_unique');
            $table->index(['organization_id', 'environment', 'id'], 'ai_balance_history');
        });
        Schema::create('ai_cost_alerts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->string('environment', 64);
            $table->string('kind', 32);
            $table->char('event_key', 64);
            $table->text('snapshot');
            $table->timestamps();
            $table->unique(['organization_id', 'environment', 'event_key'], 'ai_cost_alert_event_unique');
        });
        Schema::create('ai_cost_alert_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('alert_id')->constrained('ai_cost_alerts')->restrictOnDelete();
            $table->foreignId('recipient_user_id')->constrained('users')->restrictOnDelete();
            $table->uuid('request_key')->unique();
            $table->foreignUuid('mail_message_id')->nullable()->constrained('mail_messages')->restrictOnDelete();
            $table->string('status', 24)->default('waiting');
            $table->string('error_code', 64)->nullable();
            $table->timestamps();
            $table->unique(['alert_id', 'recipient_user_id'], 'ai_cost_alert_recipient_unique');
        });
    }

    public function down(): void
    {
        foreach (['ai_cost_charge_entries', 'ai_cost_alert_settings', 'ai_cost_balance_checkpoints', 'ai_cost_alerts', 'ai_cost_alert_deliveries'] as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException('Cannot remove recorded AI cost/alert history. Disable alerts instead.');
            }
        }
        foreach (['ai_cost_alert_deliveries', 'ai_cost_alerts', 'ai_cost_balance_checkpoints', 'ai_cost_alert_settings', 'ai_cost_charge_entries'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
