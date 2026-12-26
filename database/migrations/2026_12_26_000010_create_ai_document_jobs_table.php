<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who started a document job in a chat (1.117.0): only that person may poll it or download its file. Published into a
 * product that offers the document tools (`vendor:publish --tag=ai-client-document-jobs`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_document_jobs', function (Blueprint $table) {
            $table->id();
            $table->string('owner_ref', 64);
            $table->string('kind', 16);
            $table->string('job_id', 64);
            $table->string('conversation_ref', 64)->nullable();
            $table->string('filename')->nullable();
            $table->timestamps();
            $table->unique(['kind', 'job_id']);
            $table->index('owner_ref');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_document_jobs');
    }
};
