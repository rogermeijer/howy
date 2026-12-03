<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What knowledge is not about, said by a person: kept as an answer, so it is
 * not linked again, and judged where it goes before it counts there. What
 * does not belong here at all is ignored: kept and shown, counted nowhere.
 */
return new class extends Migration
{
    /** What a correction is about; exactly one of them. */
    private const array TARGETS = [
        'knowledge_fact_id' => 'knowledge_facts',
        'document_id' => 'documents',
        'email_id' => 'emails',
    ];

    public function up(): void
    {
        Schema::table('knowledge_facts', function (Blueprint $table) {
            $table->timestamp('ignored_at')->nullable()->after('status');
            $table->foreignId('ignored_by_user_id')->nullable()->after('ignored_at')->constrained('users')->nullOnDelete();
            // Set aside with its document, so it comes back with it.
            $table->boolean('ignored_with_document')->default(false)->after('ignored_by_user_id');
            // What it was before, to put it back as it was.
            $table->string('ignored_from', 20)->nullable()->after('ignored_with_document');
        });

        Schema::table('documents', function (Blueprint $table) {
            $table->timestamp('ignored_at')->nullable()->after('current_version_id');
            $table->foreignId('ignored_by_user_id')->nullable()->after('ignored_at')->constrained('users')->nullOnDelete();
        });

        Schema::create('knowledge_corrections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            // What it is not about; none when it is set aside or put back as a whole.
            $table->foreignId('entity_id')->nullable()->constrained()->cascadeOnDelete();

            foreach (self::TARGETS as $column => $on) {
                $table->foreignId($column)->nullable()->constrained($on)->cascadeOnDelete();
            }

            $table->string('answer', 20);
            $table->foreignId('to_entity_id')->nullable()->constrained('entities')->nullOnDelete();
            // A document's facts about it go along.
            $table->boolean('with_facts')->default(false);
            $table->string('status', 20);

            // The facts it moves, and what they contradict where they go.
            $table->jsonb('fact_ids')->nullable();
            $table->jsonb('conflicts')->nullable();

            $table->foreignId('run_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('decided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->index(['account_id', 'entity_id']);
            $table->index(['account_id', 'status']);
        });

        DB::statement('ALTER TABLE knowledge_corrections ADD CONSTRAINT knowledge_corrections_one_target CHECK (num_nonnulls('.implode(', ', array_keys(self::TARGETS)).') = 1)');
    }

    public function down(): void
    {
        Schema::dropIfExists('knowledge_corrections');

        Schema::table('documents', function (Blueprint $table) {
            $table->dropConstrainedForeignId('ignored_by_user_id');
            $table->dropColumn('ignored_at');
        });

        Schema::table('knowledge_facts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('ignored_by_user_id');
            $table->dropColumn(['ignored_at', 'ignored_with_document', 'ignored_from']);
        });
    }
};
