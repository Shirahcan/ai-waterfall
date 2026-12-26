<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Each product document's own words, page by page, so its documents can be searched (Portify plan
 * shared-document-tools-2-2026-12-26, part 09). PUBLISHED, never auto-loaded:
 * `php artisan vendor:publish --tag=ai-client-document-search`.
 *
 * `document_ref` is the product's own key for the file, the same one its DocumentLanguageSource names. `words` is
 * encrypted, so nothing in this table can be searched by a query: a search opens the few files its reader may open.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ai_document_texts')) {
            return;
        }

        Schema::create('ai_document_texts', function (Blueprint $table) {
            $table->id();
            $table->string('document_ref', 64)->unique();
            $table->string('status', 16);
            $table->longText('words')->nullable();
            $table->unsignedInteger('unread')->default(0);
            $table->boolean('with_ai')->default(true);
            // The reading that may write here. A file replaced meanwhile gets another, so an old one's words are dropped.
            $table->string('reading', 36)->nullable();
            $table->string('error', 255)->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_document_texts');
    }
};
