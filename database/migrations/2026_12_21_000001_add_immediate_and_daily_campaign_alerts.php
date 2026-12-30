<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaigns', function (Blueprint $table) {
            $table->boolean('queue_completion_notifications')->default(false);
            $table->boolean('queue_daily_summary')->default(false);
        });
        // Preserve existing subscriptions as daily summaries. Previously created runs retain their legacy behaviour.
        DB::table('campaigns')->whereNotNull('queue_summary_emails')->update(['queue_daily_summary' => true]);
        Schema::table('campaign_queue_summaries', function (Blueprint $table) {
            $table->string('report_mode')->default('legacy');
            $table->boolean('notify_on_finish')->default(false);
            $table->boolean('daily_summary')->default(false);
            $table->timestamp('daily_processed_at')->nullable();
            $table->index(['daily_summary', 'daily_processed_at', 'finished_at'], 'queue_summary_daily_due_idx');
        });
        Schema::create('campaign_daily_summary_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained()->cascadeOnDelete();
            $table->date('summary_date');
            $table->string('email', 254);
            $table->json('metrics');
            $table->string('status')->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->string('last_error')->nullable();
            $table->timestamps();
            $table->unique(['organisation_id', 'summary_date', 'email'], 'daily_summary_recipient_unique');
            $table->index(['status', 'next_attempt_at'], 'daily_summary_delivery_due_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('campaign_daily_summary_deliveries');
        Schema::table('campaign_queue_summaries', function (Blueprint $table) {
            $table->dropIndex('queue_summary_daily_due_idx');
            $table->dropColumn(['report_mode', 'notify_on_finish', 'daily_summary', 'daily_processed_at']);
        });
        Schema::table('campaigns', fn (Blueprint $table) => $table->dropColumn(['queue_completion_notifications', 'queue_daily_summary']));
    }
};
