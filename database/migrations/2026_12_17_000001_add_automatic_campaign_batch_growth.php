<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaigns', function (Blueprint $table) {
            if (! Schema::hasColumn('campaigns', 'pacing_auto_growth')) {
                $table->boolean('pacing_auto_growth')->default(false);
            }
            if (! Schema::hasColumn('campaigns', 'pacing_batch_end')) {
                $table->unsignedInteger('pacing_batch_end')->nullable();
            }
        });
    }

    public function down(): void
    {
        foreach (['pacing_batch_end', 'pacing_auto_growth'] as $column) {
            if (Schema::hasColumn('campaigns', $column)) {
                Schema::table('campaigns', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
