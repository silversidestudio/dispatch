<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaigns', function (Blueprint $table) {
            $table->json('queue_summary_emails')->nullable();
        });
        Schema::create('campaign_queue_summaries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('campaign_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('first_batch');
            $table->unsignedInteger('last_batch');
            $table->json('emails');
            $table->string('status')->default('open');
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('report_at')->nullable();
            $table->json('metrics')->nullable();
            $table->timestamps();
            $table->unique(['campaign_id', 'first_batch']);
            $table->index(['status', 'report_at']);
        });
        Schema::create('campaign_queue_summary_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campaign_queue_summary_id')->constrained()->cascadeOnDelete();
            $table->string('email', 254);
            $table->string('status')->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->string('last_error')->nullable();
            $table->timestamps();
            $table->unique(['campaign_queue_summary_id', 'email'], 'queue_summary_email_unique');
            $table->index(['status', 'next_attempt_at'], 'queue_summary_delivery_due_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('campaign_queue_summary_deliveries');
        Schema::dropIfExists('campaign_queue_summaries');
        Schema::table('campaigns', fn (Blueprint $table) => $table->dropColumn('queue_summary_emails'));
    }
};
