<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Logos and pictures a person put on a document (1.153.0): what they placed, what they took off, and the pages without
 * them, so the next change starts clean. Additive: a version made before, or without any, has none of it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fillable_versions', function (Blueprint $table) {
            $table->string('base_ref', 500)->nullable()->after('file_sha256');
            $table->char('base_sha256', 64)->nullable()->after('base_ref');
            $table->json('pictures')->nullable()->after('blanks');
            $table->json('removed')->nullable()->after('pictures');
        });
    }

    public function down(): void
    {
        Schema::table('fillable_versions', fn (Blueprint $table) => $table->dropColumn(['base_ref', 'base_sha256', 'pictures', 'removed']));
    }
};
