<?php

namespace Shirahcan\AiClient\Laravel\DocumentNotes;

/** Who is looking at the notes on one document, decided by the product (1.121.0). */
final class DocumentNoteReader
{
    /**
     * @param  string  $ref  the product's own key for the file
     * @param  string  $person  the account id, kept with what they write
     * @param  bool  $team  one of the people working on it: sees private notes, places, sends and removes them. Anybody
     *                      else sees only what was sent, and can answer it and mark it done
     * @param  bool  $mayWrite  false: they only look (a closed file)
     * @param  ?\Closure(list<string>): array<string, string>  $names  names for account ids; without it no name is shown
     * @param  ?string  $sentTo  whom a note is sent to, as the team would say it ("Maria Garcia"); null: nobody to send to
     * @param  ?\Closure(string, string): void  $happened  told what a person did ('sent' or 'answered') and the note's id,
     *                                                     so the product can tell the other side. After the change is kept
     * @param  ?\Closure(): array{0: string, 1: string}  $file  the document's bytes and name, for "Download with the notes"
     *                                                       (1.126.0). Called only when it is asked for; null: not offered
     * @param  bool  $drafts  the team may ask the assistant to draft a note about a place (1.128.0). Needs `file`
     * @param  ?string  $about  what the document is, as the reader would call it, for that draft
     */
    public function __construct(
        public readonly string $ref,
        public readonly string $person,
        public readonly bool $team = false,
        public readonly bool $mayWrite = true,
        public readonly ?\Closure $names = null,
        public readonly ?string $sentTo = null,
        public readonly ?\Closure $happened = null,
        public readonly ?\Closure $file = null,
        public readonly bool $drafts = false,
        public readonly ?string $about = null,
    ) {}
}
