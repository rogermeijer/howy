<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What an account's knowledge base is about, kept by Howy or written by an
     * administrator, and whether a document that waits for approval belongs in it.
     */
    public function up(): void
    {
        Schema::create('knowledge_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->unique()->constrained()->cascadeOnDelete();
            $table->text('text')->nullable();
            $table->string('origin', 16);
            // What the text was written from, so the same material is not written twice.
            $table->char('input_hash', 64)->nullable();
            $table->string('model')->nullable();
            $table->foreignId('edited_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('written_at')->nullable();
            $table->timestamps();
        });

        Schema::table('document_versions', function (Blueprint $table) {
            $table->json('fit')->nullable()->after('placement');
        });
    }

    public function down(): void
    {
        Schema::table('document_versions', fn (Blueprint $table) => $table->dropColumn('fit'));
        Schema::dropIfExists('knowledge_profiles');
    }
};
