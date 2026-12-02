<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('outbound_email_logs', function (Blueprint $table): void {
            $table->id();
            $table->uuid('tracking_id')->unique();
            $table->string('resend_email_id', 100)->nullable()->unique();
            $table->foreignId('event_id')->nullable()->constrained()->nullOnDelete();
            $table->string('recipient', 254);
            $table->string('subject', 500);
            $table->string('email_type', 60);
            $table->string('status', 40)->default('queued');
            $table->timestamp('queued_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('last_event_at')->nullable();
            $table->timestamps();

            $table->index(['recipient', 'sent_at']);
            $table->index(['status', 'sent_at']);
            $table->index(['event_id', 'sent_at']);
        });

        Schema::create('resend_webhook_events', function (Blueprint $table): void {
            $table->id();
            $table->string('provider_event_id', 120)->unique();
            $table->string('resend_email_id', 100)->index();
            $table->foreignId('outbound_email_log_id')->nullable()
                ->constrained('outbound_email_logs')->nullOnDelete();
            $table->string('event_type', 60);
            $table->timestamp('occurred_at');
            $table->timestamps();

            $table->index(['outbound_email_log_id', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('resend_webhook_events');
        Schema::dropIfExists('outbound_email_logs');
    }
};
