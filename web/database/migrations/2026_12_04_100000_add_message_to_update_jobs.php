<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // A release's message: one line saying what changed, for the commit.
    public function up(): void
    {
        Schema::table('update_jobs', function (Blueprint $table) {
            $table->text('message')->nullable()->after('repository');
        });
    }

    public function down(): void
    {
        Schema::table('update_jobs', function (Blueprint $table) {
            $table->dropColumn('message');
        });
    }
};
