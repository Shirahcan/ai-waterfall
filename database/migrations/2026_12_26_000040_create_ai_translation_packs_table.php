<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A document given to a human translator (ai-client 1.127.0; Portify plan shared-document-tools-2-2026-12-26, part 08).
 * PUBLISHED, never auto-loaded: `php artisan vendor:publish --tag=ai-client-translation-packs`. Names, addresses, words
 * and file names are encrypted by the model. Every `*_ref` and `asked_by` is the product's own key.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_translation_packs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('subject_ref', 100)->index();
            $table->string('document_ref', 150)->index();
            $table->string('asked_by', 100);
            $table->string('status', 16)->index();
            $table->text('title');
            $table->string('from_language', 12)->nullable();
            $table->string('to_language', 12);
            $table->text('translator_name');
            $table->text('translator_email');
            $table->text('message')->nullable();
            $table->json('rule');                       // as it stood when this was asked
            $table->longText('files')->nullable();      // encrypted: {original, pages, draft, statement, translation, affidavit, result}
            $table->string('draft_state', 16)->default('making');  // making, ready, none
            $table->string('draft_id', 64)->nullable(); // ai-service's run while it is made
            $table->string('standing', 24)->nullable();
            $table->json('statement')->nullable();      // {pages, blanks} of the declaration to sign
            $table->longText('answers')->nullable();    // encrypted, a drawn signature included
            $table->longText('events')->nullable();     // encrypted: what happened, when
            $table->char('result_sha256', 64)->nullable();
            $table->char('token_hash', 64)->unique();
            $table->text('token');
            $table->string('code_hash')->nullable();
            $table->timestamp('code_sent_at')->nullable();
            $table->unsignedTinyInteger('code_attempts')->default(0);
            $table->timestamp('verified_at')->nullable();
            $table->char('visit_hash', 64)->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('signed_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamp('purged_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_translation_packs');
    }
};
