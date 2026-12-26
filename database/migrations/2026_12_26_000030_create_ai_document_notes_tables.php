<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Notes people leave on a page of a document, and the answers to them (ai-client 1.121.0, Portify plan
 * shared-document-tools-2-2026-12-26, part 11). PUBLISHED, never auto-loaded:
 * `php artisan vendor:publish --tag=ai-client-document-notes`.
 *
 * `document_ref` is the product's own key for ONE file, so a file sent in its place starts clean. The place is in
 * fractions of the page (0 to 1), so every zoom, screen and printed copy agrees; no width or height is a point. `body` is
 * encrypted. `sent_at` null: only the team sees it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_document_notes', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('document_ref', 64);
            $table->unsignedSmallInteger('page');
            $table->decimal('x', 7, 6);
            $table->decimal('y', 7, 6);
            $table->decimal('w', 7, 6)->nullable();
            $table->decimal('h', 7, 6)->nullable();
            $table->text('body');
            $table->string('written_by', 64);
            $table->boolean('by_team')->default(true);
            $table->timestamp('sent_at')->nullable();
            $table->string('sent_by', 64)->nullable();
            $table->timestamp('done_at')->nullable();
            $table->string('done_by', 64)->nullable();
            $table->timestamps();
            $table->index(['document_ref', 'page']);
        });

        Schema::create('ai_document_note_answers', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('note_id')->constrained('ai_document_notes')->cascadeOnDelete();
            $table->text('body');
            $table->string('written_by', 64);
            $table->boolean('by_team')->default(true);
            // Said among the team before the note was sent: it stays among the team.
            $table->boolean('team_only')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_document_note_answers');
        Schema::dropIfExists('ai_document_notes');
    }
};
