<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a folder's overview was written from, as a hash: a folder that turns
 * stale while its material is the same keeps its overview, without a call.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('knowledge_topics', function (Blueprint $table) {
            $table->char('summary_input_hash', 64)->nullable()->after('summary_stale');
        });
    }

    public function down(): void
    {
        Schema::table('knowledge_topics', function (Blueprint $table) {
            $table->dropColumn('summary_input_hash');
        });
    }
};
