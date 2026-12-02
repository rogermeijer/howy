<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A layer between what sets Howy to work (a mail, an uploaded document)
     * and the work itself. A run is one piece of that work, with its status,
     * its steps and what it waits for; a mail's reading is a run that sets
     * off others. What the work brought is kept per run: how a mail was read,
     * an answer, the statements taken from it.
     */
    public function up(): void
    {
        Schema::create('runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            // The run that set it off, and the one at the top of the tree; a
            // run at the top has neither.
            $table->foreignId('parent_id')->nullable()->constrained('runs')->nullOnDelete();
            $table->foreignId('root_id')->nullable()->constrained('runs')->nullOnDelete();
            $table->string('kind', 20);
            $table->string('trigger', 20);
            $table->foreignId('triggered_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            // What it works on: a mail, or a file. A chat will be neither.
            $table->foreignId('email_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('document_version_id')->nullable()->constrained()->nullOnDelete();
            // What it was about, for when that is gone.
            $table->string('title')->nullable();
            $table->string('status', 20)->default('queued');
            $table->string('outcome', 20)->nullable();
            $table->text('error')->nullable();
            // Run again: the run it replaces, and when one replaced it.
            $table->foreignId('previous_run_id')->nullable()->constrained('runs')->nullOnDelete();
            $table->timestamp('superseded_at')->nullable();
            $table->timestamp('started_at')->nullable();
            // Its own work is done; runs it set off, or a person, may not be.
            $table->timestamp('worked_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['account_id', 'status']);
            $table->index(['account_id', 'created_at']);
            $table->index(['account_id', 'email_id']);
            $table->index(['account_id', 'document_version_id']);
            $table->index('root_id');
            $table->index('parent_id');
        });

        // Work on one thing happens once at a time.
        DB::statement("CREATE UNIQUE INDEX runs_one_active_per_version ON runs (account_id, document_version_id) WHERE kind = 'learn' AND document_version_id IS NOT NULL AND superseded_at IS NULL AND status IN ('queued', 'running', 'action_required')");
        DB::statement("CREATE UNIQUE INDEX runs_one_current_reading ON runs (account_id, email_id) WHERE kind = 'read' AND superseded_at IS NULL");

        Schema::create('run_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('run_id')->constrained()->cascadeOnDelete();
            $table->string('step', 30);
            $table->string('status', 20);
            $table->unsignedSmallInteger('attempts')->default(1);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->text('error')->nullable();
            $table->string('provider_batch_id')->nullable();
            $table->json('meta')->nullable();
            // A step that waits for someone to confirm: who, and through what.
            $table->boolean('requires_confirmation')->default(false);
            $table->string('asked', 20)->nullable();
            $table->string('asked_email')->nullable();
            $table->string('channel', 20)->nullable();
            $table->string('resolution', 20)->nullable();
            $table->foreignId('resolved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->unique(['account_id', 'run_id', 'step']);
            $table->index(['account_id', 'status']);
            $table->index('provider_batch_id');
        });

        Schema::create('email_readings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('run_id')->constrained()->cascadeOnDelete();
            $table->foreignId('email_id')->constrained()->cascadeOnDelete();
            $table->string('mode', 20)->default('addressed');
            $table->string('sender_access', 20)->default('learn_answer');
            $table->string('intent', 20)->nullable();
            $table->decimal('intent_confidence', 3, 2)->nullable();
            // How the mail was read, in one line in its own language.
            $table->text('summary')->nullable();
            $table->string('language', 10)->nullable();
            // The earlier mails of the thread that were read along.
            $table->json('context_email_ids')->nullable();
            // What followed or not, and why.
            $table->json('decisions')->nullable();
            // History too long to read as a mail, filed as a document.
            $table->foreignId('history_version_id')->nullable()->constrained('document_versions')->nullOnDelete();
            $table->timestamps();

            $table->unique(['account_id', 'run_id']);
            $table->index(['account_id', 'email_id']);
        });

        Schema::create('answers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('run_id')->constrained()->cascadeOnDelete();
            $table->text('question');
            $table->string('language', 10)->nullable();
            $table->text('answer')->nullable();
            $table->decimal('confidence', 3, 2)->nullable();
            $table->text('gaps')->nullable();
            $table->json('citations')->nullable();
            $table->string('rating', 20)->nullable();
            $table->text('rating_note')->nullable();
            $table->timestamp('rated_at')->nullable();
            $table->timestamps();

            $table->unique(['account_id', 'run_id']);
        });

        Schema::create('statements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('run_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('position');
            $table->text('statement');
            $table->char('content_hash', 64);
            $table->string('subject')->nullable();
            $table->date('valid_from')->nullable();
            $table->text('flag')->nullable();
            $table->boolean('from_history')->default(false);
            // Null until it was held against what is known.
            $table->string('verdict', 20)->nullable();
            $table->foreignId('fact_id')->nullable()->constrained('knowledge_facts')->nullOnDelete();
            $table->foreignId('existing_fact_id')->nullable()->constrained('knowledge_facts')->nullOnDelete();
            // As it read then: the fact itself can change or go.
            $table->text('existing_statement')->nullable();
            $table->text('explanation')->nullable();
            $table->string('review', 20)->nullable();
            $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->boolean('by_sender')->default(false);
            // What the sender asked to change about it, from the page in Saved!.
            $table->string('sender_choice', 20)->nullable();
            $table->text('sender_correction')->nullable();
            $table->timestamp('sender_requested_at')->nullable();
            $table->timestamp('sender_handled_at')->nullable();
            // A later mail of the thread corrected it before anyone decided.
            $table->foreignId('replaced_by_id')->nullable()->constrained('statements')->nullOnDelete();
            // The earlier statement this one corrects, while judging it.
            $table->foreignId('corrects_id')->nullable()->constrained('statements')->nullOnDelete();
            $table->timestamps();

            $table->unique(['account_id', 'run_id', 'position']);
            $table->index(['account_id', 'review']);
            $table->index('content_hash');
        });

        Schema::create('email_attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('email_id')->constrained()->cascadeOnDelete();
            // Where it is in the mail's own list (emails.attachments).
            $table->unsignedInteger('position');
            $table->string('part_id')->nullable();
            $table->char('sha256', 64)->nullable();
            $table->string('decision', 20)->nullable();
            $table->text('reason')->nullable();
            $table->foreignId('document_version_id')->nullable()->constrained()->nullOnDelete();
            // The run that decided it.
            $table->foreignId('run_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(['account_id', 'email_id', 'position']);
            $table->index(['account_id', 'document_version_id']);
        });

        Schema::table('emails', function (Blueprint $table) {
            // Why Howy did not read it; null when it did, or has yet to.
            $table->string('skip_reason', 30)->nullable();
            // The mails it was read in already.
            $table->json('skip_reference_ids')->nullable();
        });

        Schema::table('document_versions', function (Blueprint $table) {
            $table->timestamp('rejected_at')->nullable();
            $table->text('rejection_reason')->nullable();
        });

        Schema::table('ai_usage_records', function (Blueprint $table) {
            $table->foreignId('run_id')->nullable()->constrained()->nullOnDelete();
            $table->index('run_id');
        });

        Schema::table('outbound_mails', function (Blueprint $table) {
            $table->foreignId('run_id')->nullable()->constrained()->nullOnDelete();
            $table->index('run_id');
        });
    }

    public function down(): void
    {
        Schema::table('outbound_mails', fn (Blueprint $table) => $table->dropConstrainedForeignId('run_id'));
        Schema::table('ai_usage_records', fn (Blueprint $table) => $table->dropConstrainedForeignId('run_id'));
        Schema::table('document_versions', fn (Blueprint $table) => $table->dropColumn(['rejected_at', 'rejection_reason']));
        Schema::table('emails', fn (Blueprint $table) => $table->dropColumn(['skip_reason', 'skip_reference_ids']));
        Schema::dropIfExists('email_attachments');
        Schema::dropIfExists('statements');
        Schema::dropIfExists('answers');
        Schema::dropIfExists('email_readings');
        Schema::dropIfExists('run_steps');
        Schema::dropIfExists('runs');
    }
};
