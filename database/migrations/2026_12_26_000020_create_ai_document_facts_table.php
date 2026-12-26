<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * What was read out of each document, and what a person said about it (ai-client 1.118.0, Portify plan
 * shared-document-tools-2-2026-12-26, part 07). PUBLISHED, never auto-loaded:
 * `php artisan vendor:publish --tag=ai-client-document-facts`.
 *
 * `document_ref` is the product's own key for the file, the same one its DocumentLanguageSource names. `was_read` and
 * `decided` are encrypted: they hold the document's own words.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_document_facts', function (Blueprint $table) {
            $table->id();
            $table->string('document_ref', 64);
            $table->string('fact_key', 64);
            $table->text('was_read')->nullable();
            $table->boolean('to_check')->default(false);
            $table->string('decision', 16)->nullable();
            $table->text('decided')->nullable();
            $table->string('decided_by', 64)->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->unique(['document_ref', 'fact_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_document_facts');
    }
};
