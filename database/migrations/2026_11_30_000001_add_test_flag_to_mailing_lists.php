<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mailing_lists', function (Blueprint $table) {
            $table->boolean('is_test')->default(false)->after('description');
        });

        DB::table('mailing_lists')
            ->where(function ($query) {
                $query->where('name', 'like', 'Test audience %')
                    ->orWhere('description', 'Explicit single-recipient test audience; membership does not establish eligibility.');
            })
            ->update(['is_test' => true]);
    }

    public function down(): void
    {
        Schema::table('mailing_lists', function (Blueprint $table) {
            $table->dropColumn('is_test');
        });
    }
};
