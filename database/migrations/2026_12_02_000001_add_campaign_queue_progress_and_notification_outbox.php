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

        Schema::create('campaign_notification_outbox', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campaign_id')->constrained()->cascadeOnDelete();
            $table->foreignId('organisation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('event');
            $table->string('status')->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('sent_at')->nullable();
            $table->string('last_error')->nullable();
            $table->timestamps();
            $table->unique(['campaign_id', 'user_id', 'event'], 'campaign_notification_event_unique');
            $table->index(['status', 'created_at'], 'campaign_notification_retry_idx');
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
        if (! Schema::hasIndex('eligibility_records', 'eligibility_list_contact_lookup_idx')) {
            Schema::table('eligibility_records', fn (Blueprint $table) => $table->index(['organisation_id', 'mailing_list_id', 'contact_id', 'basis'], 'eligibility_list_contact_lookup_idx'));
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('campaign_notification_outbox');
        if (Schema::hasIndex('contact_mailing_list', 'mailing_list_contact_lookup_idx')) {
            Schema::table('contact_mailing_list', fn (Blueprint $table) => $table->dropIndex('mailing_list_contact_lookup_idx'));
        }
        if (Schema::hasIndex('contacts', 'contacts_organisation_id_cursor_idx')) {
            Schema::table('contacts', fn (Blueprint $table) => $table->dropIndex('contacts_organisation_id_cursor_idx'));
        }
        if (Schema::hasIndex('eligibility_records', 'eligibility_contact_basis_lookup_idx')) {
            Schema::table('eligibility_records', fn (Blueprint $table) => $table->dropIndex('eligibility_contact_basis_lookup_idx'));
        }
        if (Schema::hasIndex('eligibility_records', 'eligibility_list_contact_lookup_idx')) {
            Schema::table('eligibility_records', fn (Blueprint $table) => $table->dropIndex('eligibility_list_contact_lookup_idx'));
        }
        Schema::table('campaigns', function (Blueprint $table) {
            foreach (['recipient_snapshot_processed', 'recipient_snapshot_eligible', 'recipient_snapshot_error'] as $column) {
                if (Schema::hasColumn('campaigns', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
