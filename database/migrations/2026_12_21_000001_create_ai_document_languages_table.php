<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Each product document's language (ai-client 1.100.0, plan document-tools-2026-12-21 phase 07a1). ONE store shared by
 * every product (owner 2026-12-21: "this is shared infra"), so Portify and MployNow do not each grow a column per
 * document table. PUBLISHED, never auto-loaded: `php artisan vendor:publish --tag=ai-client-document-languages`.
 *
 * `document_ref` is the product's own key for the file, named by its DocumentLanguageSource (Portify:
 * `checklist:<row id>`). No row means "not checked yet", never English.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_document_languages', function (Blueprint $table) {
            $table->id();
            $table->string('document_ref', 64)->unique();
            $table->string('status', 16);
            $table->string('language', 12)->nullable();
            $table->decimal('confidence', 4, 3)->default(0);
            $table->string('source', 16)->nullable();
            $table->string('check_id', 64)->nullable();
            $table->string('error')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_document_languages');
    }
};
