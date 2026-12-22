<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * "View in ..." (ai-client 1.107.0, plan view-in-any-language-2026-12-22): a person can set right what was detected or
 * translated, and each reader's own language is remembered. PUBLISHED with the language store:
 * `php artisan vendor:publish --tag=ai-client-document-languages`.
 *
 * ADDITIVE ONLY: three nullable columns and two new tables. The three text columns of the notes table hold passages of
 * private documents and are written encrypted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_document_languages', function (Blueprint $table) {
            $table->string('detected_language', 12)->nullable();
            $table->string('corrected_by', 64)->nullable();
            $table->timestamp('corrected_at')->nullable();
        });

        Schema::create('ai_document_translation_notes', function (Blueprint $table) {
            $table->id();
            $table->string('document_ref', 64);
            $table->string('target', 12);
            // correction: `text` replaces the translation of `original`. report: `note` says what is wrong.
            $table->string('kind', 16);
            $table->text('original')->nullable();
            $table->text('text')->nullable();
            $table->text('note')->nullable();
            $table->string('made_by', 64)->nullable();
            $table->timestamps();
            $table->index(['document_ref', 'target', 'kind']);
        });

        Schema::create('ai_reader_languages', function (Blueprint $table) {
            $table->id();
            $table->string('reader_ref', 64)->unique();
            $table->string('language', 12);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_reader_languages');
        Schema::dropIfExists('ai_document_translation_notes');
        Schema::table('ai_document_languages', function (Blueprint $table) {
            $table->dropColumn(['detected_language', 'corrected_by', 'corrected_at']);
        });
    }
};
