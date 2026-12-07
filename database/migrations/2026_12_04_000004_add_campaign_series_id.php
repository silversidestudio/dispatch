<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('campaigns', 'campaign_series_id')) {
            Schema::table('campaigns', function (Blueprint $table) {
                $table->uuid('campaign_series_id')->nullable();
                $table->index(['organisation_id', 'campaign_series_id'], 'campaign_series_scope_idx');
            });
        }
        if (! Schema::hasColumn('campaigns', 'single_wave_only')) {
            Schema::table('campaigns', fn (Blueprint $table) => $table->boolean('single_wave_only')->default(false));
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('campaigns', 'campaign_series_scope_idx')) {
            Schema::table('campaigns', fn (Blueprint $table) => $table->dropIndex('campaign_series_scope_idx'));
        }

        if (Schema::hasColumn('campaigns', 'campaign_series_id')) {
            Schema::table('campaigns', fn (Blueprint $table) => $table->dropColumn('campaign_series_id'));
        }
        if (Schema::hasColumn('campaigns', 'single_wave_only')) {
            Schema::table('campaigns', fn (Blueprint $table) => $table->dropColumn('single_wave_only'));
        }
    }
};
