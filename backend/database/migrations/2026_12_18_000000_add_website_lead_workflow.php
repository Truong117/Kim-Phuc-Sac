<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('website_leads', function (Blueprint $table): void {
            $table->foreignId('customer_id')->nullable()->constrained('care_customers')->restrictOnDelete();
            $table->unsignedInteger('revision')->default(0);
            $table->index(['organization_id', 'status', 'id'], 'website_lead_status_index');
        });

        Schema::create('website_lead_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('website_lead_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('revision');
            $table->string('action', 16);
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('assignee_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('care_customers')->restrictOnDelete();
            $table->string('status', 24)->nullable();
            $table->text('note')->nullable();
            $table->timestamp('created_at');
            $table->unique(['website_lead_id', 'revision']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('website_lead_events');
        Schema::table('website_leads', function (Blueprint $table): void {
            $table->dropIndex('website_lead_status_index');
            $table->dropConstrainedForeignId('customer_id');
            $table->dropColumn('revision');
        });
    }
};
