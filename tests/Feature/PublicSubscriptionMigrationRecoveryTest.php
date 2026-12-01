<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PublicSubscriptionMigrationRecoveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_migration_repairs_missing_indexes_without_recreating_or_removing_existing_subscriptions(): void
    {
        $now = now();
        $organisationId = DB::table('organisations')->insertGetId([
            'name' => 'Subscription migration test',
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $mailingListId = DB::table('mailing_lists')->insertGetId([
            'organisation_id' => $organisationId,
            'name' => 'Migration recovery audience',
            'description' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('mailing_list_subscriptions')->insert([
            'organisation_id' => $organisationId,
            'mailing_list_id' => $mailingListId,
            'email' => 'existing@example.test',
            'status' => 'pending',
            'notice_version' => 'public-list-subscription-v1',
            'source' => 'hosted_subscription_page',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        Schema::table('mailing_list_subscriptions', function (Blueprint $table) {
            $table->dropIndex('mailing_list_subscriptions_confirmation_token_hash_index');
            $table->dropIndex('mailing_list_subscriptions_organisation_id_mailing_list_id_status_index');
        });

        $migration = require database_path('migrations/2026_11_27_000001_add_public_list_subscriptions.php');
        $migration->up();

        $this->assertTrue(Schema::hasIndex('mailing_list_subscriptions', 'mailing_list_subscriptions_confirmation_token_hash_index'));
        $this->assertTrue(Schema::hasIndex('mailing_list_subscriptions', 'mailing_list_subscriptions_organisation_id_mailing_list_id_status_index'));
        $this->assertDatabaseHas('mailing_list_subscriptions', [
            'organisation_id' => $organisationId,
            'mailing_list_id' => $mailingListId,
            'email' => 'existing@example.test',
        ]);
    }
}
