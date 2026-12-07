<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaigns', function (Blueprint $table) {
            if (! Schema::hasColumn('campaigns', 'pacing_batch_size')) {
                $table->unsignedInteger('pacing_batch_size')->nullable();
            }
            if (! Schema::hasColumn('campaigns', 'pacing_current_batch')) {
                $table->unsignedInteger('pacing_current_batch')->default(1);
            }
            if (! Schema::hasColumn('campaigns', 'pacing_next_batch_at')) {
                $table->timestamp('pacing_next_batch_at')->nullable();
            }
            if (! Schema::hasColumn('campaigns', 'pacing_assignment_status')) {
                $table->string('pacing_assignment_status')->default('complete');
            }
            if (! Schema::hasColumn('campaigns', 'pacing_assignment_cursor')) {
                $table->unsignedBigInteger('pacing_assignment_cursor')->default(0);
            }
            if (! Schema::hasColumn('campaigns', 'pacing_assignment_processed')) {
                $table->unsignedInteger('pacing_assignment_processed')->default(0);
            }
        });

        Schema::table('campaign_recipients', function (Blueprint $table) {
            if (! Schema::hasColumn('campaign_recipients', 'pacing_batch')) {
                $table->unsignedInteger('pacing_batch')->default(1);
            }
        });
        if (! Schema::hasIndex('campaign_recipients', 'campaign_recipient_pacing_idx')) {
            Schema::table('campaign_recipients', fn (Blueprint $table) => $table->index(['campaign_id', 'pacing_batch', 'status'], 'campaign_recipient_pacing_idx'));
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('campaign_recipients', 'campaign_recipient_pacing_idx')) {
            Schema::table('campaign_recipients', fn (Blueprint $table) => $table->dropIndex('campaign_recipient_pacing_idx'));
        }
        foreach (['pacing_batch'] as $column) {
            if (Schema::hasColumn('campaign_recipients', $column)) {
                Schema::table('campaign_recipients', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
        foreach (['pacing_batch_size', 'pacing_current_batch', 'pacing_next_batch_at', 'pacing_assignment_status', 'pacing_assignment_cursor', 'pacing_assignment_processed'] as $column) {
            if (Schema::hasColumn('campaigns', $column)) {
                Schema::table('campaigns', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
