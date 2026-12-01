<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaigns', function (Blueprint $table) {
            $table->string('bi_list_id')->nullable()->index();
        });

        Schema::table('campaign_recipients', function (Blueprint $table) {
            $table->foreignId('contact_id')->nullable()->change();
            $table->string('bi_contact_id')->nullable();
            $table->string('bi_business_id')->nullable();
            $table->string('bi_list_id')->nullable();
            $table->string('bi_approval_status')->nullable()->index();
            $table->timestamp('bi_approval_checked_at')->nullable();
            $table->timestamp('bi_approval_expires_at')->nullable();
            $table->timestamp('bi_imported_at')->nullable();
            $table->unique(['campaign_id', 'bi_contact_id'], 'campaign_bi_contact_unique');
            $table->index(['campaign_id', 'bi_approval_status', 'bi_approval_expires_at'], 'campaign_bi_approval_idx');
        });

        Schema::create('bi_list_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('campaign_id')->constrained()->cascadeOnDelete();
            $table->string('bi_list_id');
            $table->string('list_name')->nullable();
            $table->string('status')->default('queued')->index();
            $table->string('eligibility_status')->default('pending')->index();
            $table->text('cursor')->nullable();
            $table->unsignedInteger('imported_count')->default(0);
            $table->unsignedInteger('duplicate_count')->default(0);
            $table->unsignedInteger('page_count')->default(0);
            $table->string('error_code')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->unique(['campaign_id', 'bi_list_id']);
            $table->index(['organisation_id', 'status', 'updated_at']);
        });

        Schema::create('bi_feedback_outbox', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained()->cascadeOnDelete();
            $table->uuid('event_id')->unique();
            $table->text('payload');
            $table->string('status')->default('pending')->index();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->unsignedSmallInteger('last_http_status')->nullable();
            $table->string('error_code')->nullable();
            $table->timestamp('next_attempt_at')->nullable()->index();
            $table->timestamp('acknowledged_at')->nullable();
            $table->timestamps();
            $table->index(['organisation_id', 'status', 'next_attempt_at'], 'bi_outbox_retry_idx');
        });

        Schema::create('bi_delivery_outbox', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('delivery_event_id')->constrained()->cascadeOnDelete();
            $table->uuid('event_id')->unique();
            $table->text('payload');
            $table->string('status')->default('pending')->index();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->unsignedSmallInteger('last_http_status')->nullable();
            $table->string('error_code')->nullable();
            $table->timestamp('next_attempt_at')->nullable()->index();
            $table->timestamp('acknowledged_at')->nullable();
            $table->timestamps();
            $table->unique('delivery_event_id');
            $table->index(['organisation_id', 'status', 'next_attempt_at'], 'bi_delivery_outbox_retry_idx');
        });

        Schema::create('bi_sync_states', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->unique()->constrained()->cascadeOnDelete();
            $table->text('cursor')->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->string('status')->default('idle');
            $table->string('error_code')->nullable();
            $table->timestamps();
        });

        Schema::create('bi_change_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained()->cascadeOnDelete();
            $table->string('change_id', 191);
            $table->timestamp('applied_at');
            $table->unique(['organisation_id', 'change_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bi_change_receipts');
        Schema::dropIfExists('bi_sync_states');
        Schema::dropIfExists('bi_delivery_outbox');
        Schema::dropIfExists('bi_feedback_outbox');
        Schema::dropIfExists('bi_list_imports');
        Schema::table('campaign_recipients', function (Blueprint $table) {
            $table->dropUnique('campaign_bi_contact_unique');
            $table->dropIndex('campaign_bi_approval_idx');
            $table->dropColumn(['bi_contact_id', 'bi_business_id', 'bi_list_id', 'bi_approval_status', 'bi_approval_checked_at', 'bi_approval_expires_at', 'bi_imported_at']);
            $table->foreignId('contact_id')->nullable(false)->change();
        });
        Schema::table('campaigns', fn (Blueprint $table) => $table->dropColumn('bi_list_id'));
    }
};
