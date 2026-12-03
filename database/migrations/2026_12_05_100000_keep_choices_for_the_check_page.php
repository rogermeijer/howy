<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What one mail or upload brought is checked on one page and approved in one
 * go: what Howy suggests for a conflict, and what a person chose for a
 * statement, a section or a document, kept until then.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('statements', function (Blueprint $table) {
            // Which side of a conflict Howy thinks holds: new or known; null when it cannot tell.
            $table->string('holds', 10)->nullable()->after('explanation');
            $table->string('choice', 10)->nullable()->after('holds');
        });

        Schema::table('knowledge_facts', function (Blueprint $table) {
            $table->string('review_holds', 10)->nullable()->after('review_explanation');
        });

        Schema::table('document_versions', function (Blueprint $table) {
            $table->string('review_choice', 10)->nullable()->after('fit');
            // Content hash of a section => left out (true) or taken in on purpose (false).
            $table->json('left_out')->nullable()->after('review_choice');
        });
    }

    public function down(): void
    {
        Schema::table('statements', fn (Blueprint $table) => $table->dropColumn(['holds', 'choice']));
        Schema::table('knowledge_facts', fn (Blueprint $table) => $table->dropColumn('review_holds'));
        Schema::table('document_versions', fn (Blueprint $table) => $table->dropColumn(['review_choice', 'left_out']));
    }
};
