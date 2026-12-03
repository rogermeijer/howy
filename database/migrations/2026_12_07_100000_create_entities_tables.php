<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What knowledge can be about besides the organisation itself: clients,
 * projects and whatever else an account works with, each of a type the account
 * defines, with how it is recognised, how it relates to others and which
 * knowledge is about it.
 */
return new class extends Migration
{
    /** What a link can point at; exactly one of them. */
    private const array TARGETS = [
        'statement_id' => 'statements',
        'knowledge_fact_id' => 'knowledge_facts',
        'document_version_id' => 'document_versions',
        'email_id' => 'emails',
        'knowledge_topic_id' => 'knowledge_topics',
    ];

    public function up(): void
    {
        Schema::table('accounts', fn (Blueprint $table) => $table->boolean('entity_awareness')->default(false));

        Schema::create('entity_types', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            // What it is, and how to spot it: written by the account, for the model.
            $table->string('description', 500)->nullable();
            $table->string('identification', 1000)->nullable();
            $table->boolean('is_enabled')->default(true);
            $table->boolean('ai_may_propose')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        DB::statement('CREATE UNIQUE INDEX entity_types_account_name ON entity_types (account_id, lower(name))');

        Schema::create('entities', function (Blueprint $table) {
            $dimensions = (int) config('knowledge.embeddings.dimensions');

            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            // No cascade: a type in use is not removed.
            $table->foreignId('entity_type_id')->constrained();
            $table->string('name', 160);
            $table->string('normalized_name', 160);
            $table->string('description', 500)->nullable();
            $table->string('status', 20)->default('active');
            $table->string('origin', 20);
            $table->text('summary')->nullable();
            $table->boolean('summary_stale')->default(false);
            $table->vector('embedding', dimensions: $dimensions)->nullable();
            $table->timestamps();

            $table->unique(['account_id', 'entity_type_id', 'normalized_name']);
            $table->index(['account_id', 'entity_type_id', 'status']);
        });

        DB::statement('CREATE INDEX entities_embedding ON entities USING hnsw (embedding vector_cosine_ops) WITH (m = 16, ef_construction = 64)');

        Schema::create('entity_identifiers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('entity_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 20);
            $table->string('value', 255);
            $table->string('normalized_value', 255);
            $table->string('origin', 20);
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['account_id', 'entity_id', 'kind', 'normalized_value'], 'entity_identifiers_once');
            $table->index(['account_id', 'normalized_value']);
        });

        Schema::create('entity_external_refs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('entity_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 60);
            $table->string('external_id', 191);
            $table->string('url', 2048)->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->unique(['account_id', 'provider', 'external_id']);
        });

        Schema::create('entity_relation_types', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            // The same seen from the other side; null reads the same both ways.
            $table->string('inverse_name', 60)->nullable();
            $table->boolean('shares_knowledge')->default(false);
            $table->foreignId('from_entity_type_id')->nullable()->constrained('entity_types');
            $table->foreignId('to_entity_type_id')->nullable()->constrained('entity_types');
            $table->timestamps();
        });

        DB::statement('CREATE UNIQUE INDEX entity_relation_types_account_name ON entity_relation_types (account_id, lower(name))');

        Schema::create('entity_relations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('entity_relation_type_id')->constrained()->cascadeOnDelete();
            $table->foreignId('from_entity_id')->constrained('entities')->cascadeOnDelete();
            $table->foreignId('to_entity_id')->constrained('entities')->cascadeOnDelete();
            $table->string('origin', 20);
            $table->timestamps();

            $table->unique(['account_id', 'entity_relation_type_id', 'from_entity_id', 'to_entity_id'], 'entity_relations_once');
        });

        DB::statement('ALTER TABLE entity_relations ADD CONSTRAINT entity_relations_not_itself CHECK (from_entity_id <> to_entity_id)');

        Schema::create('entity_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('entity_id')->constrained()->cascadeOnDelete();

            // Foreign keys, not a morph: facts, statements and versions are
            // deleted in bulk in many places, and take their links along.
            foreach (self::TARGETS as $column => $on) {
                $table->foreignId($column)->nullable()->constrained($on)->cascadeOnDelete();
            }

            $table->string('origin', 20);
            $table->float('confidence')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['account_id', 'entity_id']);
        });

        $targets = implode(', ', array_keys(self::TARGETS));
        DB::statement("ALTER TABLE entity_links ADD CONSTRAINT entity_links_one_target CHECK (num_nonnulls({$targets}) = 1)");

        foreach (array_keys(self::TARGETS) as $column) {
            DB::statement("CREATE UNIQUE INDEX entity_links_{$column}_once ON entity_links (account_id, {$column}, entity_id) WHERE {$column} IS NOT NULL");
        }
    }

    public function down(): void
    {
        foreach (['entity_links', 'entity_relations', 'entity_relation_types', 'entity_external_refs', 'entity_identifiers', 'entities', 'entity_types'] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::table('accounts', fn (Blueprint $table) => $table->dropColumn('entity_awareness'));
    }
};
