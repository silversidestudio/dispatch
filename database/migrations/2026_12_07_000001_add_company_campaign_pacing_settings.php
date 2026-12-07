<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organisations', function (Blueprint $table) {
            if (! Schema::hasColumn('organisations', 'campaign_pacing_interval_hours')) {
                $table->unsignedSmallInteger('campaign_pacing_interval_hours')->nullable();
            }
            if (! Schema::hasColumn('organisations', 'simulation_pacing_interval_minutes')) {
                $table->unsignedSmallInteger('simulation_pacing_interval_minutes')->default(0);
            }
        });
    }

    public function down(): void
    {
        Schema::table('organisations', function (Blueprint $table) {
            if (Schema::hasColumn('organisations', 'simulation_pacing_interval_minutes')) {
                $table->dropColumn('simulation_pacing_interval_minutes');
            }
            if (Schema::hasColumn('organisations', 'campaign_pacing_interval_hours')) {
                $table->dropColumn('campaign_pacing_interval_hours');
            }
        });
    }
};
