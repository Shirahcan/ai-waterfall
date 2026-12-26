<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * One letter filled in for many people (ai-client 1.132.0; Portify plan shared-document-tools-2-2026-12-26, part 12).
 * PUBLISHED, never auto-loaded: `php artisan vendor:publish --tag=ai-client-bulk-letters`. Needs the fillable documents
 * tables. Names, addresses, cells and answers are encrypted by the models. Every `*_ref` and `asked_by` is the product's.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_bulk_letters', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('subject_ref', 100)->index();
            $table->string('asked_by', 100)->index();
            $table->foreignUuid('version_id')->constrained('fillable_versions');
            $table->string('title', 200);
            $table->string('status', 16)->index();
            $table->longText('setup')->nullable();      // encrypted: where each answer comes from, who signs, the message
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamp('emptied_at')->nullable();
            $table->timestamps();
        });

        Schema::create('ai_bulk_letter_people', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('letter_id')->constrained('ai_bulk_letters')->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->string('person_ref', 150)->nullable();
            $table->boolean('included')->default(true);
            $table->string('status', 16)->index();
            $table->longText('cells')->nullable();      // encrypted: this person's row of the spreadsheet
            $table->longText('typed')->nullable();      // encrypted: what was written for this person by hand
            $table->longText('ready')->nullable();      // encrypted: {name, email, answers} exactly as it goes
            $table->char('email_key', 64)->nullable()->index(); // a keyed hash, so a second letter to one address shows
            $table->uuid('request_id')->nullable()->unique();
            $table->string('problem', 500)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->unique(['letter_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_bulk_letter_people');
        Schema::dropIfExists('ai_bulk_letters');
    }
};
