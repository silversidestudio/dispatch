<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organisations', function (Blueprint $table) {
            if (! Schema::hasColumn('organisations', 'public_subscriptions_enabled')) {
                $table->boolean('public_subscriptions_enabled')->default(false);
            }

            if (! Schema::hasColumn('organisations', 'privacy_policy_url')) {
                $table->string('privacy_policy_url')->nullable();
            }
        });

        Schema::table('mailing_lists', function (Blueprint $table) {
            if (! Schema::hasColumn('mailing_lists', 'subscription_page_enabled')) {
                $table->boolean('subscription_page_enabled')->default(false);
            }

            if (! Schema::hasColumn('mailing_lists', 'subscription_token')) {
                $table->string('subscription_token', 64)->nullable();
            }

            if (! Schema::hasColumn('mailing_lists', 'subscriber_page_description')) {
                $table->text('subscriber_page_description')->nullable();
            }
        });

        Schema::table('eligibility_records', function (Blueprint $table) {
            if (! Schema::hasColumn('eligibility_records', 'mailing_list_id')) {
                $table->foreignId('mailing_list_id')->nullable()->after('contact_id');
            }
        });

        $this->ensureForeignKey('eligibility_records', 'mailing_list_id', 'mailing_lists', 'restrict');
        $this->ensureIndex('eligibility_records', ['organisation_id', 'contact_id', 'mailing_list_id', 'basis'], false, 'eligibility_scope_lookup');

        if (! Schema::hasTable('mailing_list_subscriptions')) {
            Schema::create('mailing_list_subscriptions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('organisation_id')->constrained()->cascadeOnDelete();
                $table->foreignId('mailing_list_id')->constrained()->cascadeOnDelete();
                $table->string('email', 254);
                $table->string('first_name', 120)->nullable();
                $table->string('last_name', 120)->nullable();
                $table->string('status', 20)->default('pending');
                $table->string('confirmation_token_hash', 64)->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->timestamp('requested_at')->nullable();
                $table->string('notice_version', 120)->default('public-list-subscription-v1');
                $table->string('source', 120)->default('hosted_subscription_page');
                $table->timestamps();
            });
        } else {
            $this->ensureSubscriptionColumns();
        }

        $this->ensureIndex('mailing_lists', ['subscription_token'], true, 'mailing_lists_subscription_token_unique');
        $this->ensureIndex('mailing_list_subscriptions', ['confirmation_token_hash'], false, 'mailing_list_subscriptions_confirmation_token_hash_index');
        $this->ensureIndex('mailing_list_subscriptions', ['organisation_id', 'mailing_list_id', 'email'], true, 'list_subscription_unique_address');
        $this->ensureIndex('mailing_list_subscriptions', ['organisation_id', 'mailing_list_id', 'status'], false, 'mailing_list_subscriptions_organisation_id_mailing_list_id_status_index');
        $this->ensureForeignKey('mailing_list_subscriptions', 'organisation_id', 'organisations', 'cascade');
        $this->ensureForeignKey('mailing_list_subscriptions', 'mailing_list_id', 'mailing_lists', 'cascade');
    }

    public function down(): void
    {
        throw new LogicException('This migration is forward-only to protect existing subscription records. Roll back application code without rolling back this schema.');
    }

    private function ensureSubscriptionColumns(): void
    {
        foreach (['id', 'organisation_id', 'mailing_list_id', 'email'] as $column) {
            if (! Schema::hasColumn('mailing_list_subscriptions', $column)) {
                throw new LogicException("Cannot safely resume the subscription migration: mailing_list_subscriptions.{$column} is missing.");
            }
        }

        Schema::table('mailing_list_subscriptions', function (Blueprint $table) {
            if (! Schema::hasColumn('mailing_list_subscriptions', 'first_name')) {
                $table->string('first_name', 120)->nullable();
            }
            if (! Schema::hasColumn('mailing_list_subscriptions', 'last_name')) {
                $table->string('last_name', 120)->nullable();
            }
            if (! Schema::hasColumn('mailing_list_subscriptions', 'status')) {
                $table->string('status', 20)->default('pending');
            }
            if (! Schema::hasColumn('mailing_list_subscriptions', 'confirmation_token_hash')) {
                $table->string('confirmation_token_hash', 64)->nullable();
            }
            if (! Schema::hasColumn('mailing_list_subscriptions', 'expires_at')) {
                $table->timestamp('expires_at')->nullable();
            }
            if (! Schema::hasColumn('mailing_list_subscriptions', 'requested_at')) {
                $table->timestamp('requested_at')->nullable();
            }
            if (! Schema::hasColumn('mailing_list_subscriptions', 'notice_version')) {
                $table->string('notice_version', 120)->default('public-list-subscription-v1');
            }
            if (! Schema::hasColumn('mailing_list_subscriptions', 'source')) {
                $table->string('source', 120)->default('hosted_subscription_page');
            }
            if (! Schema::hasColumn('mailing_list_subscriptions', 'created_at')) {
                $table->timestamp('created_at')->nullable();
            }
            if (! Schema::hasColumn('mailing_list_subscriptions', 'updated_at')) {
                $table->timestamp('updated_at')->nullable();
            }
        });
    }

    private function ensureIndex(string $tableName, array $columns, bool $unique, string $name): void
    {
        $exists = collect(Schema::getIndexes($tableName))->contains(function (array $index) use ($columns, $unique) {
            return $index['columns'] === $columns && $index['unique'] === $unique;
        });

        if ($exists) {
            return;
        }

        Schema::table($tableName, function (Blueprint $table) use ($columns, $unique, $name) {
            if ($unique) {
                $table->unique($columns, $name);
            } else {
                $table->index($columns, $name);
            }
        });
    }

    private function ensureForeignKey(string $tableName, string $column, string $targetTable, string $onDelete): void
    {
        foreach (Schema::getForeignKeys($tableName) as $foreignKey) {
            if ($foreignKey['columns'] === [$column] && $foreignKey['foreign_table'] === $targetTable) {
                if (strtolower($foreignKey['on_delete']) !== $onDelete) {
                    throw new LogicException("Cannot safely resume the subscription migration: {$tableName}.{$column} has an unexpected delete rule.");
                }

                return;
            }
        }

        Schema::table($tableName, function (Blueprint $table) use ($column, $targetTable, $onDelete) {
            $table->foreign($column)
                ->references('id')
                ->on($targetTable)
                ->onDelete($onDelete);
        });
    }
};
