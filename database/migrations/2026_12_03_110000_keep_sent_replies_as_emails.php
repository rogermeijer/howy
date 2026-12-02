<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A reply Howy sends is an email of its thread like any other, linked to
     * the mail log it was sent from.
     */
    public function up(): void
    {
        Schema::table('emails', function (Blueprint $table) {
            $table->foreignId('sent_mail_id')->nullable()->constrained('outbound_mails')->nullOnDelete();
            $table->unique(['account_id', 'sent_mail_id']);
        });
    }

    public function down(): void
    {
        Schema::table('emails', function (Blueprint $table) {
            $table->dropUnique(['account_id', 'sent_mail_id']);
            $table->dropConstrainedForeignId('sent_mail_id');
        });
    }
};
