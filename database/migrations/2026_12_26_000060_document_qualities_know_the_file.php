<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * An answer follows the FILE to wherever it is stored (ai-client 1.138.0): the same bytes, the same answer. PUBLISHED with
 * the quality store: `php artisan vendor:publish --tag=ai-client-document-quality`.
 *
 * ADDITIVE ONLY: one nullable column (a SHA-256 of the file, never its words) and its index.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_document_qualities', function (Blueprint $table) {
            $table->char('content_hash', 64)->nullable()->index();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('ai_document_qualities', 'content_hash')) {
            return;
        }
        Schema::table('ai_document_qualities', function (Blueprint $table) {
            $table->dropIndex(['content_hash']);
            $table->dropColumn('content_hash');
        });
    }
};
