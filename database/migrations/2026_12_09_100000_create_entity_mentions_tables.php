<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What Howy thinks a name in a mail or document means, and what a person said
 * of it: the question on the check page, and the memory of its answer. Until
 * it is approved, what waits is about it only through its mention.
 */
return new class extends Migration
{
    /** What a mention can be about; exactly one of them. */
    private const array TARGETS = [
        'statement_id' => 'statements',
        'knowledge_fact_id' => 'knowledge_facts',
        'document_version_id' => 'document_versions',
    ];

    public function up(): void
    {
        Schema::create('entity_mentions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('run_id')->nullable()->constrained()->nullOnDelete();
            // Null: an organisation of no kind the account keeps track of.
            $table->foreignId('entity_type_id')->nullable()->constrained()->nullOnDelete();

            // As it was written, and how it is compared.
            $table->string('mention', 160);
            $table->string('normalized_mention', 160);
            $table->text('context')->nullable();

            // What Howy makes of it; null when it has no idea.
            $table->string('suggestion', 20)->nullable();
            $table->boolean('certain')->default(false);
            $table->foreignId('suggested_entity_id')->nullable()->constrained('entities')->nullOnDelete();
            $table->jsonb('candidate_ids')->nullable();
            $table->string('new_name', 160)->nullable();
            $table->jsonb('new_aliases')->nullable();
            $table->text('reason')->nullable();

            // What a person says of it.
            $table->string('resolution', 20)->nullable();
            $table->foreignId('chosen_entity_id')->nullable()->constrained('entities')->nullOnDelete();
            $table->foreignId('chosen_type_id')->nullable()->constrained('entity_types')->nullOnDelete();
            $table->string('chosen_name', 160)->nullable();
            $table->boolean('remember')->default(false);
            $table->foreignId('resolved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();

            // What counts now: the person's answer, else Howy's.
            $table->string('answer', 20)->nullable();
            $table->foreignId('entity_id')->nullable()->constrained()->nullOnDelete();

            // What is about it is being judged again.
            $table->timestamp('judging_at')->nullable();
            // Approved: it is linked, or it was nothing to link.
            $table->timestamp('settled_at')->nullable();
            $table->timestamps();

            $table->index(['account_id', 'normalized_mention']);
            $table->index(['account_id', 'run_id']);
        });

        Schema::create('entity_mention_targets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('entity_mention_id')->constrained()->cascadeOnDelete();

            foreach (self::TARGETS as $column => $on) {
                $table->foreignId($column)->nullable()->constrained($on)->cascadeOnDelete();
            }

            $table->timestamps();

            $table->index(['account_id', 'entity_mention_id']);
        });

        $targets = implode(', ', array_keys(self::TARGETS));
        DB::statement("ALTER TABLE entity_mention_targets ADD CONSTRAINT entity_mention_targets_one CHECK (num_nonnulls({$targets}) = 1)");

        foreach (array_keys(self::TARGETS) as $column) {
            DB::statement("CREATE UNIQUE INDEX entity_mention_targets_{$column}_once ON entity_mention_targets (account_id, {$column}, entity_mention_id) WHERE {$column} IS NOT NULL");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('entity_mention_targets');
        Schema::dropIfExists('entity_mentions');
    }
};
