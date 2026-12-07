<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organisations', function (Blueprint $table) {
            if (! Schema::hasColumn('organisations', 'sendgrid_account_started_at')) {
                $table->date('sendgrid_account_started_at')->nullable();
            }
            if (! Schema::hasColumn('organisations', 'sendgrid_warmup_ip_type')) {
                $table->string('sendgrid_warmup_ip_type', 20)->nullable();
            }
            if (! Schema::hasColumn('organisations', 'sendgrid_native_warmup_confirmed_at')) {
                $table->timestamp('sendgrid_native_warmup_confirmed_at')->nullable();
            }
            if (! Schema::hasColumn('organisations', 'sendgrid_warmup_started_at')) {
                $table->timestamp('sendgrid_warmup_started_at')->nullable();
            }
            if (! Schema::hasColumn('organisations', 'sendgrid_warmup_paused_at')) {
                $table->timestamp('sendgrid_warmup_paused_at')->nullable();
            }
            if (! Schema::hasColumn('organisations', 'sendgrid_warmup_pause_reason')) {
                $table->string('sendgrid_warmup_pause_reason', 500)->nullable();
            }
            if (! Schema::hasColumn('organisations', 'sendgrid_warmup_reviewed_at')) {
                $table->timestamp('sendgrid_warmup_reviewed_at')->nullable();
            }
        });

        Schema::create('sendgrid_warmup_budgets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained()->cascadeOnDelete();
            $table->date('usage_date');
            $table->unsignedInteger('reserved')->default(0);
            $table->timestamps();
            $table->unique(['organisation_id', 'usage_date']);
        });

        Schema::create('sendgrid_warmup_reservations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained()->cascadeOnDelete();
            $table->date('usage_date');
            $table->char('correlation_hash', 64)->unique();
            $table->unsignedBigInteger('campaign_recipient_id')->nullable()->index();
            $table->timestamps();
            $table->index(['organisation_id', 'usage_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sendgrid_warmup_reservations');
        Schema::dropIfExists('sendgrid_warmup_budgets');
        Schema::table('organisations', function (Blueprint $table) {
            foreach (['sendgrid_account_started_at', 'sendgrid_warmup_ip_type', 'sendgrid_native_warmup_confirmed_at', 'sendgrid_warmup_started_at', 'sendgrid_warmup_paused_at', 'sendgrid_warmup_pause_reason', 'sendgrid_warmup_reviewed_at'] as $column) {
                if (Schema::hasColumn('organisations', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
