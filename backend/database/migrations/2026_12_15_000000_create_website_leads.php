<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('website_lead_routes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->string('source', 80);
            $table->foreignId('assignee_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('revision')->default(0);
            $table->timestamps();
            $table->unique(['organization_id', 'source']);
        });
        Schema::create('website_leads', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->string('source', 80);
            $table->uuid('event_id');
            $table->unsignedBigInteger('wp_record_id');
            $table->char('payload_hash', 64);
            $table->string('name', 100);
            $table->string('phone', 24);
            $table->string('product_slug', 200);
            $table->string('product_name', 255);
            $table->boolean('consent');
            $table->boolean('is_test')->default(false);
            $table->timestamp('submitted_at');
            $table->foreignId('assignee_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('status', 24)->default('NEW');
            $table->text('note')->nullable();
            $table->string('mail_status', 24)->default('queued');
            $table->text('mail_payload');
            $table->unsignedBigInteger('mail_connection_id')->nullable();
            $table->unsignedInteger('mail_connection_revision')->nullable();
            $table->unsignedSmallInteger('mail_attempts')->default(0);
            $table->timestamp('mail_available_at')->nullable();
            $table->timestamp('mail_started_at')->nullable();
            $table->timestamp('mail_accepted_at')->nullable();
            $table->string('mail_error_code', 80)->nullable();
            $table->string('mail_provider_message_id')->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'source', 'event_id'], 'website_lead_event_unique');
            $table->index(['organization_id', 'assignee_user_id', 'created_at'], 'website_lead_owner_index');
            $table->index(['mail_status', 'mail_available_at'], 'website_lead_pending_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('website_leads');
        Schema::dropIfExists('website_lead_routes');
    }
};
