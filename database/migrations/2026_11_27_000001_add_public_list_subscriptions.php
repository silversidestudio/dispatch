<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organisations', function (Blueprint $table) {
            $table->boolean('public_subscriptions_enabled')->default(false);
            $table->string('privacy_policy_url')->nullable();
        });

        Schema::table('mailing_lists', function (Blueprint $table) {
            $table->boolean('subscription_page_enabled')->default(false);
            $table->string('subscription_token', 64)->nullable()->unique();
            $table->text('subscriber_page_description')->nullable();
        });

        Schema::table('eligibility_records', function (Blueprint $table) {
            $table->foreignId('mailing_list_id')->nullable()->after('contact_id')->constrained('mailing_lists')->restrictOnDelete();
            $table->index(['organisation_id', 'contact_id', 'mailing_list_id', 'basis'], 'eligibility_scope_lookup');
        });

        Schema::create('mailing_list_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('mailing_list_id')->constrained()->cascadeOnDelete();
            $table->string('email', 254);
            $table->string('first_name', 120)->nullable();
            $table->string('last_name', 120)->nullable();
            $table->string('status', 20)->default('pending');
            $table->string('confirmation_token_hash', 64)->nullable()->index();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('requested_at')->nullable();
            $table->string('notice_version', 120)->default('public-list-subscription-v1');
            $table->string('source', 120)->default('hosted_subscription_page');
            $table->timestamps();
            $table->unique(['organisation_id', 'mailing_list_id', 'email'], 'list_subscription_unique_address');
            $table->index(['organisation_id', 'mailing_list_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mailing_list_subscriptions');

        Schema::table('eligibility_records', function (Blueprint $table) {
            $table->dropIndex('eligibility_scope_lookup');
            $table->dropConstrainedForeignId('mailing_list_id');
        });

        Schema::table('mailing_lists', function (Blueprint $table) {
            $table->dropUnique(['subscription_token']);
            $table->dropColumn(['subscription_page_enabled', 'subscription_token', 'subscriber_page_description']);
        });

        Schema::table('organisations', function (Blueprint $table) {
            $table->dropColumn(['public_subscriptions_enabled', 'privacy_policy_url']);
        });
    }
};
