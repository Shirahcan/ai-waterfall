<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Fillable documents (ai-client 1.108.0, Portify plan fillable-documents-2026-12-24, phase 04a). PUBLISHED, never
 * auto-loaded: `php artisan vendor:publish --tag=ai-client-fillable`.
 *
 * ⚠ Every `*_ref` is the PRODUCT'S own key in its own words ("consultant:12", "case:88"): nothing here knows what a
 * case or a client is, so there is no foreign key to a product's table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fillable_templates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('owner_ref', 100)->nullable()->index();
            $table->string('name', 200);
            $table->boolean('reusable')->default(true);
            $table->unsignedInteger('current_version')->default(0);  // 0: nothing checked yet, so nothing can be sent
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
        });

        Schema::create('fillable_versions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('template_id')->constrained('fillable_templates')->cascadeOnDelete();
            $table->unsignedInteger('number');
            $table->string('file_ref', 500);
            $table->char('file_sha256', 64);
            $table->json('pages');
            $table->json('roles');
            $table->json('blanks');
            $table->string('checked_by_ref', 100);
            $table->timestamp('created_at')->nullable();
            $table->unique(['template_id', 'number']);
        });

        Schema::create('fillable_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('version_id')->constrained('fillable_versions')->restrictOnDelete();
            $table->string('subject_ref', 100)->nullable()->index();
            $table->string('sender_ref', 100);
            $table->string('title', 200);
            $table->text('message')->nullable();
            $table->string('ordering', 16)->default('together');
            $table->string('status', 16)->default('draft');
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->string('end_reason', 500)->nullable();
            $table->string('result_ref', 500)->nullable();
            $table->char('result_sha256', 64)->nullable();
            $table->timestamps();
            $table->index(['status', 'expires_at']);
        });

        Schema::create('fillable_participants', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('request_id')->constrained('fillable_requests')->cascadeOnDelete();
            $table->string('role_key', 60)->nullable();
            $table->string('person_ref', 100)->nullable()->index();
            $table->string('name', 200);
            $table->string('email', 254)->nullable();
            $table->string('does', 16)->default('complete');
            $table->unsignedSmallInteger('position')->default(1);
            $table->string('on_behalf_of', 200)->nullable();
            $table->string('status', 16)->default('waiting');
            $table->timestamp('invited_at')->nullable();
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('done_at')->nullable();
            $table->json('identity')->nullable();
            $table->timestamps();
        });

        Schema::create('fillable_answers', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('request_id')->constrained('fillable_requests')->cascadeOnDelete();
            $table->foreignUuid('participant_id')->nullable()->constrained('fillable_participants')->cascadeOnDelete();
            $table->string('blank_id', 60);
            $table->mediumText('value')->nullable();  // encrypted: a drawn signature is an image, so not TEXT
            $table->string('source', 16);
            $table->timestamps();
            $table->unique(['request_id', 'blank_id']);
        });

        Schema::create('fillable_events', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('request_id')->constrained('fillable_requests')->cascadeOnDelete();
            $table->unsignedInteger('number');
            $table->uuid('participant_id')->nullable();
            $table->string('kind', 32);
            $table->string('actor', 200)->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('agent', 300)->nullable();
            $table->text('details')->nullable();  // JSON text as hashed: a JSON column may reorder its keys
            $table->string('happened_at', 32);    // the exact text that was hashed, UTC with microseconds
            $table->char('previous', 64);
            $table->char('hash', 64);
            $table->unique(['request_id', 'number']);
        });
    }

    public function down(): void
    {
        foreach (['events', 'answers', 'participants', 'requests', 'versions', 'templates'] as $name) {
            Schema::dropIfExists('fillable_'.$name);
        }
    }
};
