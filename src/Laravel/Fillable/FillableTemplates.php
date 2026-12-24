<?php

namespace Shirahcan\AiClient\Laravel\Fillable;

use Illuminate\Support\Facades\DB;
use Shirahcan\AiClient\Laravel\Fillable\Models\FillableTemplate;
use Shirahcan\AiClient\Laravel\Fillable\Models\FillableVersion;

/**
 * Documents people prepared, and their checked versions (1.108.0, fillable-documents 04a).
 *
 * The AI's reading is a SUGGESTION and is never saved as a version by itself: check() is called with what a person
 * looked at and approved, and records who that was.
 */
final class FillableTemplates
{
    public function __construct(private readonly FillableFiles $files) {}

    public function create(string $name, ?string $ownerRef = null, bool $reusable = true): FillableTemplate
    {
        return FillableTemplate::query()->create(['name' => mb_substr(trim($name), 0, 200), 'owner_ref' => $ownerRef,
            'reusable' => $reusable, 'current_version' => 0])->refresh();
    }

    /**
     * Freezes what a person checked as the next version. Requests already sent keep the version they were sent with.
     *
     * @param  string  $pdf  the fixed PDF every rect refers to (AiDocuments::fillableFile), never the original upload
     *
     * @throws LayoutProblem naming everything still to fix; nothing is stored then
     */
    public function check(FillableTemplate $template, string $pdf, array $pages, array $roles, array $blanks, string $checkedByRef): FillableVersion
    {
        $layout = Layout::checked($pages, $roles, $blanks);
        if (! str_starts_with($pdf, '%PDF-')) {
            throw new LayoutProblem(['The document itself is missing. Upload it again.']);
        }
        $ref = $this->files->put($pdf, $template->name.'.pdf');

        return DB::transaction(function () use ($template, $pdf, $layout, $checkedByRef, $ref) {
            $number = 1 + (int) FillableTemplate::query()->whereKey($template->getKey())->lockForUpdate()->value('current_version');
            $version = $template->versions()->create($layout + ['number' => $number, 'file_ref' => $ref,
                'file_sha256' => hash('sha256', $pdf), 'checked_by_ref' => $checkedByRef]);
            $template->update(['current_version' => $number]);

            return $version;
        });
    }

    /** Kept for the requests made from it, no longer offered. */
    public function archive(FillableTemplate $template): void
    {
        $template->update(['archived_at' => $template->archived_at ?? now()]);
    }
}
