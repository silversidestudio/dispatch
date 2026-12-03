<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaigns', function (Blueprint $table) {
            if (! Schema::hasColumn('campaigns', 'recipient_snapshot_processed')) {
                $table->unsignedInteger('recipient_snapshot_processed')->default(0);
            }
            if (! Schema::hasColumn('campaigns', 'recipient_snapshot_eligible')) {
                $table->unsignedInteger('recipient_snapshot_eligible')->default(0);
            }
            if (! Schema::hasColumn('campaigns', 'recipient_snapshot_error')) {
                $table->text('recipient_snapshot_error')->nullable();
            }
        });

        if (! Schema::hasIndex('contact_mailing_list', 'mailing_list_contact_lookup_idx')) {
            Schema::table('contact_mailing_list', fn (Blueprint $table) => $table->index(['mailing_list_id', 'contact_id'], 'mailing_list_contact_lookup_idx'));
        }
        if (! Schema::hasIndex('contacts', 'contacts_organisation_id_cursor_idx')) {
            Schema::table('contacts', fn (Blueprint $table) => $table->index(['organisation_id', 'id'], 'contacts_organisation_id_cursor_idx'));
        }
        if (! Schema::hasIndex('eligibility_records', 'eligibility_contact_basis_lookup_idx')) {
            Schema::table('eligibility_records', fn (Blueprint $table) => $table->index(['organisation_id', 'contact_id', 'basis'], 'eligibility_contact_basis_lookup_idx'));
        }
        if (! Schema::hasIndex('campaign_recipients', 'campaign_recipient_delivery_status_idx')) {
            Schema::table('campaign_recipients', fn (Blueprint $table) => $table->index(['campaign_id', 'delivery_status'], 'campaign_recipient_delivery_status_idx'));
        }
    }

    public function down(): void
    {
        foreach ([
            ['contact_mailing_list', 'mailing_list_contact_lookup_idx'],
            ['contacts', 'contacts_organisation_id_cursor_idx'],
            ['eligibility_records', 'eligibility_contact_basis_lookup_idx'],
            ['campaign_recipients', 'campaign_recipient_delivery_status_idx'],
        ] as [$tableName, $index]) {
            if (Schema::hasIndex($tableName, $index)) {
                Schema::table($tableName, fn (Blueprint $table) => $table->dropIndex($index));
            }
        }
        foreach (['recipient_snapshot_processed', 'recipient_snapshot_eligible', 'recipient_snapshot_error'] as $column) {
            if (Schema::hasColumn('campaigns', $column)) {
                Schema::table('campaigns', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
