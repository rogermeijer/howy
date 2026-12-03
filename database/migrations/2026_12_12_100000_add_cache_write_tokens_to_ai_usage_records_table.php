<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Input tokens a call wrote to the provider's prompt cache. They cost more
 * than plain input (1.25 times, at OpenAI), so they are counted apart from
 * the tokens read from it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_usage_records', function (Blueprint $table) {
            $table->unsignedInteger('cache_write_input_tokens')->default(0)->after('cached_input_tokens');
        });
    }

    public function down(): void
    {
        Schema::table('ai_usage_records', function (Blueprint $table) {
            $table->dropColumn('cache_write_input_tokens');
        });
    }
};
