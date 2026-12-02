<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Folders are thematic. What a project or a relation is, and which knowledge
 * is about it, is kept as an entity; no folder was ever of another kind.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('knowledge_topics', fn (Blueprint $table) => $table->dropColumn('kind'));
    }

    public function down(): void
    {
        Schema::table('knowledge_topics', fn (Blueprint $table) => $table->string('kind', 20)->default('theme'));
    }
};
