<?php

namespace Shirahcan\AiClient\Laravel\DocumentJobs;

use Illuminate\Support\Facades\Route;

/**
 * What the assistant's file card calls, mounted by the product INSIDE its signed-in API group and behind its own switch:
 *
 *   Route::middleware(['auth:...', DocumentToolsOn::class])->group(fn () => DocumentJobRoutes::mount('assistant/document-jobs'));
 *
 *   GET {path}/{kind}/{id}        {status, note?, error?}
 *   GET {path}/{kind}/{id}/file   the file, as an attachment
 */
final class DocumentJobRoutes
{
    public static function mount(string $path = 'ai/document-jobs'): void
    {
        $path = trim($path, '/').'/{kind}/{id}';
        $kinds = implode('|', DocumentJobs::KINDS);
        Route::get($path, [DocumentJobController::class, 'show'])->where('kind', $kinds)->name('ai.document-jobs.show');
        Route::get($path.'/file', [DocumentJobController::class, 'file'])->where('kind', $kinds)->name('ai.document-jobs.file');
    }
}
