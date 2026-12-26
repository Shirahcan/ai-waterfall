<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Whether each uploaded document can be read (ai-client 1.116.0, Portify plan shared-document-tools-2-2026-12-26, part 03).
 * PUBLISHED, never auto-loaded: `php artisan vendor:publish --tag=ai-client-document-quality`.
 *
 * `document_ref` is the product's own key for the file, the same one its DocumentLanguageSource names. No row means "not
 * checked", never "fine".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_document_qualities', function (Blueprint $table) {
            $table->id();
            $table->string('document_ref', 64)->unique();
            $table->string('status', 16);
            $table->string('verdict', 8)->nullable();
            $table->json('problems')->nullable();
            $table->json('pages')->nullable();
            $table->string('check_id', 64)->nullable();
            $table->string('error')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_document_qualities');
    }
};
