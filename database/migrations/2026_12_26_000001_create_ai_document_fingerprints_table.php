<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Each product document's fingerprint (ai-client 1.114.0, plan shared-document-tools-2 part 10): the SHA-256 of the file's
 * own bytes, so the same file sent twice can be told. ONE store shared by every product, as document languages are.
 * PUBLISHED, never auto-loaded: `php artisan vendor:publish --tag=ai-client-document-fingerprints`.
 *
 * `document_ref` is the product's own key for the file, the same one its DocumentLanguageSource uses. No row, or no
 * hash, means "not read yet", never "no twin". No index on the hash: it is only compared among refs the product names.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ai_document_fingerprints')) {
            return;
        }

        Schema::create('ai_document_fingerprints', function (Blueprint $table) {
            $table->id();
            $table->string('document_ref', 64)->unique();
            $table->char('content_hash', 64)->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_document_fingerprints');
    }
};
