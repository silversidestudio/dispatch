<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organisations', function (Blueprint $table) {
            $table->unsignedInteger('sendgrid_warmup_stage_index')->default(0);
            $table->timestamp('sendgrid_warmup_stage_started_at')->nullable();
            $table->timestamp('sendgrid_health_checked_at')->nullable();
            $table->json('sendgrid_health_summary')->nullable();
            $table->timestamp('sendgrid_health_hold_at')->nullable();
            $table->string('sendgrid_health_hold_reason', 500)->nullable();
        });
        Schema::table('delivery_events', function (Blueprint $table) {
            $table->index(['organisation_id', 'provider', 'occurred_at'], 'sg_health_events_window');
        });
    }

    public function down(): void
    {
        Schema::table('delivery_events', fn (Blueprint $table) => $table->dropIndex('sg_health_events_window'));
        Schema::table('organisations', fn (Blueprint $table) => $table->dropColumn([
            'sendgrid_warmup_stage_index', 'sendgrid_warmup_stage_started_at',
            'sendgrid_health_checked_at', 'sendgrid_health_summary',
            'sendgrid_health_hold_at', 'sendgrid_health_hold_reason',
        ]));
    }
};
