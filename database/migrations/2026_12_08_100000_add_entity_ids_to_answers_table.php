<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Which clients or projects an answer was given for; null for one that
     * looked at everything.
     */
    public function up(): void
    {
        Schema::table('answers', function (Blueprint $table) {
            $table->jsonb('entity_ids')->nullable()->after('language');
        });
    }

    public function down(): void
    {
        Schema::table('answers', function (Blueprint $table) {
            $table->dropColumn('entity_ids');
        });
    }
};
