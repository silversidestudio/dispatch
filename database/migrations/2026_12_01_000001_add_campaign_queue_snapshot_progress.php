<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach ([
            'recipient_snapshot_status' => fn (Blueprint $table) => $table->string('recipient_snapshot_status')->default('complete'),
            'recipient_snapshot_cursor' => fn (Blueprint $table) => $table->unsignedBigInteger('recipient_snapshot_cursor')->nullable(),
            'recipient_snapshot_max_contact_id' => fn (Blueprint $table) => $table->unsignedBigInteger('recipient_snapshot_max_contact_id')->nullable(),
            'recipient_snapshot_started_at' => fn (Blueprint $table) => $table->timestamp('recipient_snapshot_started_at')->nullable(),
            'recipient_snapshot_finished_at' => fn (Blueprint $table) => $table->timestamp('recipient_snapshot_finished_at')->nullable(),
        ] as $column => $add) {
            if (! Schema::hasColumn('campaigns', $column)) {
                Schema::table('campaigns', $add);
            }
        }
        if (! Schema::hasIndex('campaigns', 'campaign_snapshot_status_idx')) {
            Schema::table('campaigns', fn (Blueprint $table) => $table->index(['recipient_snapshot_status', 'status'], 'campaign_snapshot_status_idx'));
        }

        if (! Schema::hasColumn('campaign_recipients', 'queue_reserved_at')) {
            Schema::table('campaign_recipients', fn (Blueprint $table) => $table->timestamp('queue_reserved_at')->nullable());
        }
        if (! Schema::hasIndex('campaign_recipients', 'campaign_recipient_queue_dispatch_idx')) {
            Schema::table('campaign_recipients', fn (Blueprint $table) => $table->index(['campaign_id', 'status', 'next_attempt_at', 'queue_reserved_at'], 'campaign_recipient_queue_dispatch_idx'));
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('campaigns', 'campaign_snapshot_status_idx')) {
            Schema::table('campaigns', fn (Blueprint $table) => $table->dropIndex('campaign_snapshot_status_idx'));
        }
        foreach ([
            'recipient_snapshot_status',
            'recipient_snapshot_cursor',
            'recipient_snapshot_max_contact_id',
            'recipient_snapshot_started_at',
            'recipient_snapshot_finished_at',
        ] as $column) {
            if (Schema::hasColumn('campaigns', $column)) {
                Schema::table('campaigns', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }

        if (Schema::hasIndex('campaign_recipients', 'campaign_recipient_queue_dispatch_idx')) {
            Schema::table('campaign_recipients', fn (Blueprint $table) => $table->dropIndex('campaign_recipient_queue_dispatch_idx'));
        }
        if (Schema::hasColumn('campaign_recipients', 'queue_reserved_at')) {
            Schema::table('campaign_recipients', fn (Blueprint $table) => $table->dropColumn('queue_reserved_at'));
        }
    }
};
