<?php

namespace Shirahcan\AiClient\Laravel\Fillable;

use Shirahcan\AiClient\Laravel\Fillable\Models\FillableEvent;
use Shirahcan\AiClient\Laravel\Fillable\Models\FillableRequest;

/**
 * The page added to the end of a finished document: who did what, when and how the product knew it was them.
 * English by default; a product binds its own subclass for another language, brand or legal wording.
 */
class SigningRecord
{
    /** @return array{title: string, intro: string, sections: list<array{heading: string, rows: list<array{0: string, 1: string}>}>, footer: string} */
    public function build(FillableRequest $request, string $head): array
    {
        $events = $request->events()->get();
        $sections = [['heading' => 'Document', 'rows' => [
            ['Title', $request->title], ['Reference', (string) $request->getKey()],
            ['Sent', $this->when($events->firstWhere('kind', 'sent'))],
            ['Original (SHA-256)', $request->version->file_sha256],
        ]]];
        foreach ($request->participants()->where('does', '!=', 'copy')->get() as $who) {
            $theirs = $events->where('participant_id', $who->getKey());
            $done = $theirs->whereIn('kind', ['finished', 'approved', FillableRequests::ON_PAPER])->last();
            $details = (array) json_decode((string) $done?->details, true);
            $moved = $theirs->where('kind', 'readdressed')->last(); // whoever opened it before that was somebody else
            $rows = [
                ['Email', (string) $who->email],
                ['On behalf of', (string) $who->on_behalf_of],
                ['Address corrected', $this->when($moved)],
                ['Opened', $this->when($theirs->where('kind', 'opened')->firstWhere('number', '>', $moved?->number ?? 0))],
                [match (true) {
                    $done?->kind === FillableRequests::ON_PAPER => 'Signed on paper, taken',
                    $who->does === 'approve' => 'Approved',
                    default => 'Finished',
                }, $this->when($done)],
                ['Paper copy (SHA-256)', (string) ($details['paper'] ?? '')],
                ['Agreed to', (string) ($details['agreed_to'] ?? '')],
                ['Identity', implode(', ', array_filter((array) ($who->identity ?? []), 'is_string'))],
                ['Address used', $done?->kind === FillableRequests::ON_PAPER ? '' : (string) $done?->ip], // that was whoever looked at it
            ];
            $sections[] = ['heading' => $who->name, 'rows' => array_values(array_filter($rows, fn ($r) => $r[1] !== ''))];
        }

        return ['title' => 'Signing record', 'intro' => 'This page was added when everybody had finished. Times are UTC.',
            'sections' => $sections, 'footer' => "Record of events (SHA-256): {$head}"];
    }

    protected function when(?FillableEvent $event): string
    {
        return $event === null ? '' : substr($event->happened_at, 0, 10).' '.substr($event->happened_at, 11, 8);
    }
}
