<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaign_recipients', function (Blueprint $table) {
            if (! Schema::hasColumn('campaign_recipients', 'horizon_enqueued_at')) {
                $table->timestamp('horizon_enqueued_at')->nullable();
            }
        });

        if (! Schema::hasIndex('campaign_recipients', 'campaign_recipient_horizon_enqueued_idx')) {
            Schema::table('campaign_recipients', fn (Blueprint $table) => $table->index(['campaign_id', 'horizon_enqueued_at'], 'campaign_recipient_horizon_enqueued_idx'));
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('campaign_recipients', 'campaign_recipient_horizon_enqueued_idx')) {
            Schema::table('campaign_recipients', fn (Blueprint $table) => $table->dropIndex('campaign_recipient_horizon_enqueued_idx'));
        }

        if (Schema::hasColumn('campaign_recipients', 'horizon_enqueued_at')) {
            Schema::table('campaign_recipients', fn (Blueprint $table) => $table->dropColumn('horizon_enqueued_at'));
        }
    }
};
