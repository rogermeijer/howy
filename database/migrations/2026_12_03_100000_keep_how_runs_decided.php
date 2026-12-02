<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Why the model read a mail or worded an answer as it did, and what the
     * search gave it to answer from, the sources it left out included.
     */
    public function up(): void
    {
        Schema::table('email_readings', function (Blueprint $table) {
            $table->text('reasoning')->nullable();
        });

        Schema::table('answers', function (Blueprint $table) {
            $table->text('reasoning')->nullable();
            $table->json('considered')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('email_readings', fn (Blueprint $table) => $table->dropColumn('reasoning'));
        Schema::table('answers', fn (Blueprint $table) => $table->dropColumn(['reasoning', 'considered']));
    }
};
