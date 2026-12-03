<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Finding what is known already about a client, a project or a whole kind is a
 * run of its own, and what it linked can be taken back.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('runs', function (Blueprint $table) {
            $table->foreignId('entity_id')->nullable()->after('document_version_id')->constrained()->nullOnDelete();
            $table->foreignId('entity_type_id')->nullable()->after('entity_id')->constrained()->nullOnDelete();
        });

        Schema::table('entity_links', function (Blueprint $table) {
            $table->foreignId('run_id')->nullable()->after('confidence')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('entity_links', fn (Blueprint $table) => $table->dropConstrainedForeignId('run_id'));

        Schema::table('runs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('entity_id');
            $table->dropConstrainedForeignId('entity_type_id');
        });
    }
};
