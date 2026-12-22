<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Whether each person's assistant panel is open, on their account (ai-client 1.104.0). PUBLISHED, never auto-loaded:
 * `php artisan vendor:publish --tag=ai-client-panel`. One row per account; no row reads as closed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ai_panel_states')) {
            return;
        }
        Schema::create('ai_panel_states', function (Blueprint $table) {
            $table->string('user_ref', 64)->primary();
            $table->boolean('open')->default(false);
            $table->timestamp('updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_panel_states');
    }
};
