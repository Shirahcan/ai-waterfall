<?php

namespace Shirahcan\AiClient;

use Shirahcan\AiClient\Exceptions\AiPausedException;
use Shirahcan\AiClient\Exceptions\AiRequestRefusedException;

/**
 * Document tools on ai-service (1.98.0; plan document-tools-2026-12-21). First: a document's language, so a product
 * can offer a translated view to a reader who does not read it.
 *
 * A text PDF or Word file is identified from its own text with no AI; a scan or a photo (JPEG, PNG, WebP) has one
 * page read by the AI waterfall (sensitive credentials only). Never an OCR guess.
 *
 * ⚠ QUEUED, NEVER INSIDE A REQUEST. language() returns at once with an id; call languageStatus() from a queued job
 * until it is ready or failed. A repeat of the same file is a cache hit (ready at once).
 */
class AiDocuments
{
    /** The key a drafted note is canned under: {"note": "Please sign on this line."}. */
    public const NOTE_DRAFT_TASK = 'shared.document.note_draft';

    /** The key a document read is canned under ({@see AiClient::cannedWhen()}). */
    public const READ_TASK = 'shared.document.read_data';

    /** What a resume gives away, canned as {"hide": [{"text", "kind", "say"}], "skills": []}. */
    public const PRIVATE_DETAILS_TASK = 'shared.document.private_details';

    /** Stands in the second reading for what the first one found. */
    public const HIDDEN = '[hidden]';

    public function __construct(private AiClient $client) {}

    /**
     * The words in a resume that give away who the person is or where they worked, and the skills it shows (1.145.0).
     * It chooses WHAT is private and never rewrites anything: give `denyList()` to the anonymizer, for the file and for
     * its text, and both hide the same words.
     *
     * Read twice, the second time with everything found blanked out: one reading of a long resume missed whole employers
     * and referees on one run and not the next (measured 2026-12-10). Both must answer, so a failure throws as
     * {@see AiClient::runTask()} does, and a half-read resume is never returned.
     *
     * ⚠ TWO MODEL CALLS, IN A QUEUED JOB. Never inside a page's request.
     */
    public function privateDetails(string $words): PrivateDetails
    {
        $words = mb_scrub($words, 'UTF-8');
        $found = $this->readPrivateDetails($words, 'First reading: list everything.');
        $left = $words;
        $texts = array_column($found->hide, 'text');
        usort($texts, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        foreach ($texts as $text) {
            $left = preg_replace('/'.preg_quote($text, '/').'/iu', self::HIDDEN, $left) ?? $left;
        }

        return $found->with($this->readPrivateDetails($left, 'Second reading. What was already found is written '.self::HIDDEN.'. List only an '
            .'employer, client, person, address or personal detail that was missed. Schools, universities, course providers, certificate issuers, '
            .'software and tools stay, as above. Usually nothing is left and the list is empty. Give no skills.'));
    }

    private function readPrivateDetails(string $words, string $reading): PrivateDetails
    {
        return PrivateDetails::fromAnswer($this->client->runTask(self::PRIVATE_DETAILS_TASK, ['reading' => $reading, 'words' => $words])->array());
    }

    public function language(string $bytes, string $filename): DocumentLanguage
    {
        return DocumentLanguage::fromAnswer($this->client->postMultipart('api/v1/documents/language',
            [['name' => 'file', 'contents' => $bytes, 'filename' => $filename]], 120));
    }

    public function languageStatus(string $id): DocumentLanguage
    {
        return DocumentLanguage::fromAnswer($this->client->getJson('api/v1/documents/language/'.rawurlencode($id)));
    }

    /**
     * A translated view (1.99.0): in place for a text PDF or Word file, a clean template for a scan or photo. A WORKING
     * translation, never a certified one. To translate an anonymized copy, send the anonymizer's RESULT file.
     *
     * @param  string  $target  the reader's language code ("en")
     * @param  ?string  $sourceLanguage  the document's language when already known (from language()), else detected
     * @param  list<array{original: string, text: string}>  $corrections  a reader's own wording, by original passage
     *                                                                    (1.107.0): laid out again with no AI
     * @param  bool  $keepLook  a scan or photo comes back drawn again as the page it is (1.112.0), instead of in a clean
     *                          template; what cannot be drawn well still comes back in the template (`keptItsLook()`)
     * @param  bool  $keepPictures  with `$keepLook`, the scan's own logos and photographs back in their places (1.153.0).
     *                              Its signatures and stamps never come back: a new page that carries one looks signed
     */
    public function translate(string $bytes, string $filename, string $target, ?string $sourceLanguage = null, array $corrections = [],
        bool $keepLook = false, bool $keepPictures = false): DocumentTranslation
    {
        $parts = [['name' => 'file', 'contents' => $bytes, 'filename' => $filename], ['name' => 'target', 'contents' => $target]];
        if ($sourceLanguage !== null && $sourceLanguage !== '') {
            $parts[] = ['name' => 'source_language', 'contents' => $sourceLanguage];
        }
        if ($corrections !== []) {
            $parts[] = ['name' => 'corrections', 'contents' => (string) json_encode(array_values($corrections), JSON_UNESCAPED_UNICODE)];
        }
        if ($keepLook) {
            $parts[] = ['name' => 'rewrite_as', 'contents' => $keepPictures ? 'page_pictures' : 'page'];
        }

        return DocumentTranslation::fromAnswer($this->client->postMultipart('api/v1/documents/translate', $parts, 180));
    }

    public function translationStatus(string $id): DocumentTranslation
    {
        return DocumentTranslation::fromAnswer($this->client->getJson('api/v1/documents/translate/'.rawurlencode($id)));
    }

    /**
     * Each piece of the original beside its translation (1.107.0), for a reader checking it.
     *
     * @return list<array{original: string, text: string, corrected: bool}>
     */
    public function translationPassages(string $id): array
    {
        return array_values((array) ($this->client->getJson('api/v1/documents/translate/'.rawurlencode($id).'/passages')['passages'] ?? []));
    }

    /**
     * The translated document. `$asPdf`: a Word result laid out as PDF pages.
     *
     * @return array{bytes: string, content_type: string, filename: ?string}
     */
    public function translationFile(string $id, bool $asPdf = false): array
    {
        return $this->client->getBytes('api/v1/documents/translate/'.rawurlencode($id).'/file'.($asPdf ? '?format=pdf' : ''));
    }

    /**
     * Exact edits to a PDF or Word file, applied in order (1.102.0): `['op' => 'replace', 'find', 'with', 'occurrence'?]`,
     * `['op' => 'fill', 'field', 'value']`, `['op' => 'convert', 'to' => 'pdf']`. A digitally signed file fails with
     * the reason. Queued: poll editStatus().
     *
     * @param  list<array<string, mixed>>  $operations
     */
    public function edit(string $bytes, string $filename, array $operations): DocumentToolRun
    {
        return DocumentToolRun::fromAnswer($this->client->postMultipart('api/v1/documents/edit', [
            ['name' => 'file', 'contents' => $bytes, 'filename' => $filename],
            ['name' => 'operations', 'contents' => (string) json_encode(array_values($operations), JSON_UNESCAPED_UNICODE)],
        ], 180));
    }

    /**
     * Any PDF, Word file, scan or photo as fixed pages with its blanks found and named (1.108.0), for a person to
     * check and then use as a form. The file is not kept: store fillableFile() and the blanks yourself.
     *
     * `$facts` are KEYS AND MEANINGS your product can fill in ("client_name" => "the client's full legal name"), never
     * the values: a blank comes back with the matching key and you fill it from your own data. A signed, locked or
     * Adobe-only file fails with the reason. Queued: poll fillableStatus().
     *
     * @param  list<array{key: string, name: string}>  $roles  the people you already know take part
     * @param  array<string, string>  $facts
     * @param  bool  $photos  your screens know a blank of type `photo` (1.153.0); otherwise such a place comes back as `file`
     */
    public function fillable(string $bytes, string $filename, array $roles = [], array $facts = [], bool $photos = false): FillableDocument
    {
        $parts = [['name' => 'file', 'contents' => $bytes, 'filename' => $filename]];
        foreach (array_filter(['roles' => array_values($roles), 'facts' => $facts]) as $name => $value) {
            $parts[] = ['name' => $name, 'contents' => (string) json_encode($value, JSON_UNESCAPED_UNICODE)];
        }

        if ($photos) {
            $parts[] = ['name' => 'photos', 'contents' => '1'];
        }

        return FillableDocument::fromAnswer($this->client->postMultipart('api/v1/documents/fillable', $parts, 180));
    }

    public function fillableStatus(string $id): FillableDocument
    {
        return FillableDocument::fromAnswer($this->client->getJson('api/v1/documents/fillable/'.rawurlencode($id)));
    }

    /** @return array{bytes: string, content_type: string, filename: ?string} the fixed PDF every position refers to */
    public function fillableFile(string $id): array
    {
        return $this->client->getBytes('api/v1/documents/fillable/'.rawurlencode($id).'/file');
    }

    /**
     * A second AI look at a document somebody is editing (1.109.0): changes to accept or refuse, never applied.
     *
     * `$request` is what the person asked for in their own words ("the tenant fills in section 3"). Empty: only blanks
     * that were missed, and names for the ones without. Send the layout as it is NOW; nothing is remembered between
     * calls. Only call it because a person asked. Queued: poll revisionStatus().
     *
     * @param  list<array{key: string, name: string}>  $roles
     * @param  list<array<string, mixed>>  $blanks
     * @param  array<string, string>  $facts  keys and meanings, never values
     */
    public function reviseFillable(string $pdf, array $roles, array $blanks, string $request = '', array $facts = [], string $filename = 'document.pdf',
        bool $photos = false): FillableRevision
    {
        $json = fn (mixed $v) => (string) json_encode($v, JSON_UNESCAPED_UNICODE);
        $parts = [
            ['name' => 'file', 'contents' => $pdf, 'filename' => 'document.pdf'],
            ['name' => 'filename', 'contents' => $filename],
            ['name' => 'layout', 'contents' => $json(['roles' => array_values($roles), 'blanks' => array_values($blanks)])],
        ];
        if (trim($request) !== '') {
            $parts[] = ['name' => 'request', 'contents' => $request];
        }
        if ($facts !== []) {
            $parts[] = ['name' => 'facts', 'contents' => $json($facts)];
        }

        if ($photos) {
            $parts[] = ['name' => 'photos', 'contents' => '1'];
        }

        return FillableRevision::fromAnswer($this->client->postMultipart('api/v1/documents/fillable-revisions', $parts, 180));
    }

    public function revisionStatus(string $id): FillableRevision
    {
        return FillableRevision::fromAnswer($this->client->getJson('api/v1/documents/fillable-revisions/'.rawurlencode($id)));
    }

    /**
     * Answers and signatures set onto a prepared PDF (1.108.0). No AI, about a second, and ai-service stores nothing.
     *
     * Each item is a blank from fillableStatus() (id, page, rect, type, source) plus `value`: a string; true or false
     * for a tick box; `['image' => base64 picture, 'crop' => [left, top, right, bottom] as shares of it]` for a photo, with the
     * item's own `fit` of `whole` or `fill` (1.153.0); `['image' => base64 PNG or JPEG]` or `['typed' => name]` for a signature or initials. An empty
     * value leaves the place empty. A place that cannot be set refuses the whole file, naming it.
     *
     * @param  list<array<string, mixed>>  $items
     * @param  array{title?: string, intro?: string, sections?: list<array{heading: string, rows: list<array{0: string, 1: string}>}>, footer?: string}  $record
     *
     * `$record` is added as pages at the end: who signed, when and how, in your words. Empty for none.
     */
    public function fillPlaces(string $pdf, array $items, array $record = []): FilledDocument
    {
        return FilledDocument::fromAnswer($this->client->postMultipart('api/v1/documents/fill-places', array_values(array_filter([
            ['name' => 'file', 'contents' => $pdf, 'filename' => 'document.pdf'],
            ['name' => 'items', 'contents' => (string) json_encode(array_values($items), JSON_UNESCAPED_UNICODE)],
            $record === [] ? null : ['name' => 'record', 'contents' => (string) json_encode($record, JSON_UNESCAPED_UNICODE)],
        ])), 120));
    }

    /**
     * The logos, photos and other pictures a prepared PDF's pages carry (1.153.0), likeliest branding first when there are
     * many. No AI: they are measured, so a signature may be among them and a PERSON says which one is the logo.
     *
     * @return list<PagePicture>
     */
    public function findPictures(string $pdf): array
    {
        return array_map(PagePicture::fromAnswer(...), array_values((array) ($this->pictures('find', $pdf)['pictures'] ?? [])));
    }

    /**
     * What stands inside a box somebody drew on a page (1.153.0): a logo taken out of a letter, a scan or a photo of one.
     * A page that is itself a picture is copied only as sharp as it was scanned: `width` says so honestly.
     *
     * @param  list<float>  $rect  left, top, right, bottom in points on the page as a reader sees it
     * @param  bool  $clear  take the paper away behind it
     */
    public function takePicture(string $pdf, int $page, array $rect, bool $clear = true): PagePicture
    {
        return PagePicture::fromAnswer($this->pictures('take', $pdf, [
            ['name' => 'page', 'contents' => (string) $page], ['name' => 'rect', 'contents' => (string) json_encode(array_values($rect))],
            ['name' => 'clear', 'contents' => $clear ? '1' : '0']]));
    }

    /**
     * An uploaded picture made ready to place (1.153.0): the right way up, at most 2000 dots, nothing hidden in it. PNG,
     * JPEG, WebP, HEIC or SVG. `$clear` takes a plain background away; `cleared` says whether it could be.
     */
    public function tidyPicture(string $bytes, bool $clear = false): PagePicture
    {
        return PagePicture::fromAnswer($this->pictures('tidy', $bytes, [['name' => 'clear', 'contents' => $clear ? '1' : '0']], 'picture'));
    }

    /**
     * Pictures set on a PDF's pages, and old ones taken off (1.153.0). No AI, nothing stored. For a document people fill in
     * or sign, give them to `FillableTemplates::check()` instead: it keeps the clean page too.
     *
     * @param  list<array{id: string, bytes: string, name?: string, page: int, rect: list<float>, on?: string, behind?: bool, opacity?: float}>  $pictures
     *                                                                                                                                             `on`: this | first | every | rest (all but the first)
     * @param  list<array{pages: list<int>, rect: list<float>, how: string}>  $removed  as findPictures() gave them
     */
    public function placePictures(string $pdf, array $pictures, array $removed = []): FilledDocument
    {
        $asked = array_map(fn (array $p) => ['image' => base64_encode($p['bytes'])] + array_diff_key($p, ['bytes' => 1]), array_values($pictures));

        return FilledDocument::fromAnswer($this->pictures('place', $pdf, [
            ['name' => 'pictures', 'contents' => (string) json_encode($asked, JSON_UNESCAPED_UNICODE), 'filename' => 'pictures.json'],
            ['name' => 'removed', 'contents' => (string) json_encode(array_values($removed))]]));
    }

    /** @param  list<array<string, string>>  $parts */
    private function pictures(string $do, string $bytes, array $parts = [], string $filename = 'document.pdf'): array
    {
        return $this->client->postMultipart('api/v1/documents/page-images/'.$do, [['name' => 'file', 'contents' => $bytes, 'filename' => $filename], ...$parts], 120);
    }

    /**
     * Pictures of a PDF's pages, for ai-ui's `/fillable` screens to draw over (1.108.0). No AI; ten pages at a time, so
     * ask again from `$first + 10` until nothing comes. Keep them beside the document rather than drawing them again.
     *
     * @return array<int, string> JPEG bytes by page number, counted from 0
     */
    public function pagePictures(string $pdf, int $first = 0, int $count = 10, int $width = 1240): array
    {
        $answer = $this->client->postMultipart('api/v1/documents/page-pictures', [
            ['name' => 'file', 'contents' => $pdf, 'filename' => 'document.pdf'],
            ['name' => 'first', 'contents' => (string) $first],
            ['name' => 'count', 'contents' => (string) $count],
            ['name' => 'width', 'contents' => (string) $width],
        ], 60);

        return array_map(fn (array $p) => (string) base64_decode((string) $p['jpeg']), array_column((array) ($answer['pictures'] ?? []), null, 'page'));
    }

    /**
     * An Office file (Word, Excel, PowerPoint, OpenDocument, RTF, CSV, text) laid out as PDF pages (1.111.0). No AI, a
     * few seconds, nothing stored. For a screen that shows files, use the `ViewAsPdf` middleware instead of this.
     */
    public function asPdf(string $bytes, string $filename): string
    {
        return FilledDocument::fromAnswer($this->client->postMultipart('api/v1/documents/as-pdf',
            [['name' => 'file', 'contents' => $bytes, 'filename' => $filename !== '' ? $filename : 'document']], 150))->pdf;
    }

    /**
     * A prepared PDF as a form anybody can fill in, in a browser or any PDF reader (1.111.0). No AI, nothing stored.
     *
     * `$blanks` are the checked ones from fillableStatus(). One may carry `value` (already there when the form opens),
     * and `fixed` => true prints that value on the page instead, so nobody filling it in can change it. A blank that
     * takes a file cannot be on a form: its id comes back in `leftOut`, for you to say so.
     *
     * @param  list<array<string, mixed>>  $blanks
     */
    public function formPdf(string $pdf, array $blanks): FormDocument
    {
        $answer = $this->client->postMultipart('api/v1/documents/form-pdf', [
            ['name' => 'file', 'contents' => $pdf, 'filename' => 'document.pdf'],
            ['name' => 'blanks', 'contents' => (string) json_encode(array_values($blanks), JSON_UNESCAPED_UNICODE)],
        ], 60);

        return new FormDocument(FilledDocument::fromAnswer($answer)->pdf, (int) ($answer['fields'] ?? 0), array_values((array) ($answer['left_out'] ?? [])));
    }

    /**
     * A copy of a PDF or a photo with numbered marks where people left notes, and the notes at the end (1.126.0). No AI,
     * nothing stored, and what you send in is not changed. Any Office file through asPdf() first.
     *
     * `$notes` in the order they are numbered: `['page' => 4, 'x' => 0.6, 'y' => 0.8, 'w' => null, 'h' => null, 'text' =>
     * 'Sign here', 'by' => 'Dara', 'at' => 'Dec 26, 2026', 'flag' => 'Done', 'answers' => [['by', 'at', 'text']]]`; places
     * are fractions of the page. `by`, `at` and `flag` are printed as you write them.
     *
     * @param  list<array<string, mixed>>  $notes
     */
    public function withNotes(string $bytes, string $filename, array $notes, string $title = 'Notes', string $pageWord = 'Page'): string
    {
        return FilledDocument::fromAnswer($this->client->postMultipart('api/v1/documents/notes-copy', [
            ['name' => 'file', 'contents' => $bytes, 'filename' => $filename !== '' ? $filename : 'document'],
            ['name' => 'notes', 'contents' => (string) json_encode(array_values($notes), JSON_UNESCAPED_UNICODE)],
            ['name' => 'title', 'contents' => mb_substr($title, 0, 200)],
            ['name' => 'page_word', 'contents' => $pageWord],
        ], 60))->pdf;
    }

    /**
     * A note drafted about a place somebody pointed at on a page (1.128.0), from what is seen there and the few words they
     * may have written (`$said`). Only call it because a person asked; they read and change it before anybody else sees it.
     * Queued: poll noteDraftStatus(). A PDF or a picture; an Office file through asPdf() first.
     *
     * @param  array{page: int, x: float, y: float, w?: ?float, h?: ?float}  $place  fractions of the page
     * @param  ?string  $about  what the document is, as the reader would call it ("Lease")
     * @return array{id: string, status: string, note: ?string}  `note` null once ready: nothing there is plainly to be done
     */
    public function noteDraft(string $bytes, string $filename, array $place, ?string $about = null, ?string $said = null, string $locale = 'en'): array
    {
        if (is_array($canned = $this->client->cannedAnswer(self::NOTE_DRAFT_TASK))) {
            return self::draft(['id' => AiClient::CANNED, 'status' => DocumentToolRun::READY] + $canned);
        }
        $parts = [['name' => 'file', 'contents' => $bytes, 'filename' => $filename !== '' ? $filename : 'document']];
        foreach (array_filter($place + ['about' => $about, 'said' => $said, 'locale' => $locale], fn ($v) => $v !== null && $v !== '') as $name => $value) {
            $parts[] = ['name' => $name, 'contents' => (string) $value];
        }

        return self::draft($this->client->postMultipart('api/v1/documents/note-draft', $parts, 60));
    }

    /** @return array{id: string, status: string, note: ?string} */
    public function noteDraftStatus(string $id): array
    {
        return self::draft($this->client->getJson('api/v1/documents/note-draft/'.rawurlencode($id)));
    }

    private static function draft(array $a): array
    {
        return ['id' => (string) ($a['id'] ?? ''), 'status' => (string) ($a['status'] ?? DocumentToolRun::FAILED), 'note' => isset($a['note']) ? (string) $a['note'] : null];
    }

    /**
     * Named facts read out of a document (1.113.0): passport details, an expiry date, the amounts on a pay stub. PDF,
     * Word (.docx), JPEG, PNG or WebP; any other Office file through asPdf() first.
     *
     * `$fields` is the name of a set kept in ai-service ("passport", "permit", "pay_stub", "bank_statement",
     * "language_test") or a list of your own: `['key' => 'net_pay', 'kind' => 'number', 'means' => 'the net pay for this
     * period']`. Kinds: text, long_text, date, number, yes_no, choice (with `options`), list.
     *
     * The same file and fields are read once in seven days (`$fresh` reads again). Only call it because a person gave
     * this document to be read. Queued: poll readStatus(), or readAndWait() from a job.
     *
     * @param  string|list<array{key: string, kind: string, means: string, options?: list<string>, machine?: string}>  $fields
     */
    public function read(string $bytes, string $filename, string|array $fields, bool $fresh = false): DocumentRead
    {
        // A test walk's stand-in reading: {"values": {"expiry_date": {"value": "2025-06-30", ...}}}.
        if (is_array($canned = $this->client->cannedAnswer(self::READ_TASK))) {
            return DocumentRead::fromAnswer(['id' => AiClient::CANNED, 'status' => DocumentToolRun::READY,
                'metadata' => ['provider' => AiClient::CANNED, 'model' => AiClient::CANNED]] + $canned);
        }

        return DocumentRead::fromAnswer($this->client->postMultipart('api/v1/documents/read', array_values(array_filter([
            ['name' => 'file', 'contents' => $bytes, 'filename' => $filename !== '' ? $filename : 'document'],
            is_string($fields) ? ['name' => 'set', 'contents' => $fields]
                : ['name' => 'fields', 'contents' => (string) json_encode(array_values($fields), JSON_UNESCAPED_UNICODE)],
            $fresh ? ['name' => 'fresh', 'contents' => '1'] : null,
        ])), 60));
    }

    public function readStatus(string $id): DocumentRead
    {
        return DocumentRead::fromAnswer($this->client->getJson('api/v1/documents/read/'.rawurlencode($id)));
    }

    /**
     * read(), then the answer. ⚠ FROM A QUEUED JOB ONLY: it holds its worker for as long as the reading takes. Still
     * pending after `$seconds`: it comes back as it is, and readStatus() has the answer later; nothing is paid twice.
     *
     * @param  string|list<array<string, mixed>>  $fields
     */
    public function readAndWait(string $bytes, string $filename, string|array $fields, int $seconds = 120, bool $fresh = false): DocumentRead
    {
        $read = $this->read($bytes, $filename, $fields, $fresh);
        for ($until = microtime(true) + $seconds; $read->isPending() && microtime(true) < $until;) {
            usleep(1_500_000);
            $read = $this->readStatus($read->id);
        }

        return $read;
    }

    /**
     * Every page's words, to search a document by: exact from the file, a scan's read from its picture once. Only call it
     * because a person searches. Queued: poll wordsStatus(). To search what your product holds, use
     * `Laravel\DocumentSearch\DocumentSearch`, which keeps the words and does all of this.
     *
     * @param  ?bool  $ai  false: no AI, so a scanned page comes back unread. Null: as your product has it (pauseWhen())
     */
    public function words(string $bytes, string $filename, ?bool $ai = null): DocumentWords
    {
        return DocumentWords::fromAnswer($this->client->postMultipart('api/v1/documents/words', [
            ['name' => 'file', 'contents' => $bytes, 'filename' => $filename !== '' ? $filename : 'document'],
            ['name' => 'ai', 'contents' => ($ai ?? AiClient::pausedReason() === null) ? '1' : '0'],
        ], 60));
    }

    public function wordsStatus(string $id): DocumentWords
    {
        return DocumentWords::fromAnswer($this->client->getJson('api/v1/documents/words/'.rawurlencode($id)));
    }

    /**
     * words(), then the answer: any document's text (a resume, a letter, a transcript), for a caller that reasons over
     * words. `->text()` joins the pages. Ask isReady(), then isTheFilesFault(): a file nobody can open is not an outage.
     *
     * ⚠ It holds its worker, so from a queued job where you can. Where a person is waiting on the request itself, keep
     * `$seconds` short and send only a file you could not read yourself. Still pending after that: it comes back as it
     * is, and wordsStatus() has the answer later; nothing is paid twice.
     */
    public function wordsAndWait(string $bytes, string $filename, int $seconds = 60, ?bool $ai = null, int $everyMs = 700): DocumentWords
    {
        $words = $this->words($bytes, $filename, $ai);
        for ($until = microtime(true) + $seconds; $words->isPending() && microtime(true) < $until;) {
            usleep($everyMs * 1000);
            $words = $this->wordsStatus($words->id);
        }

        return $words;
    }

    /** The named sets, this product's own versions included. @return list<array{key: string, name: string, fields: list<array>, edited: bool, updated_by: ?string}> */
    public function fieldSets(): array
    {
        return array_values((array) ($this->client->getJson('api/v1/documents/field-sets')['sets'] ?? []));
    }

    /**
     * What changed between two versions of a document (1.119.0): PDF, Word, a scan or a photo, in any mix. Code finds the
     * changes; a model only says what each means, in `$language`. Only call it because a person asked. Queued: poll
     * comparisonStatus(). For a screen, use `Laravel\Documents\Comparisons` and ai-ui's `CompareView`.
     *
     * While your product has paid AI paused (AiClient::pauseWhen()), it is compared without any: the changes in text files
     * are all there, unexplained, and scanned pages come back as unread.
     */
    public function compare(string $before, string $beforeName, string $after, string $afterName, string $language = 'English'): DocumentComparison
    {
        return DocumentComparison::fromAnswer($this->client->postMultipart('api/v1/documents/compare', [
            ['name' => 'before', 'contents' => $before, 'filename' => $beforeName !== '' ? $beforeName : 'document'],
            ['name' => 'after', 'contents' => $after, 'filename' => $afterName !== '' ? $afterName : 'document'],
            ['name' => 'language', 'contents' => $language],
            ['name' => 'ai', 'contents' => AiClient::pausedReason() !== null ? '0' : '1'],
        ], 60));
    }

    public function comparisonStatus(string $id): DocumentComparison
    {
        return DocumentComparison::fromAnswer($this->client->getJson('api/v1/documents/compare/'.rawurlencode($id)));
    }

    /** One side as the PDF every position refers to. @return array{bytes: string, content_type: string, filename: ?string} */
    public function comparisonFile(string $id, string $side): array
    {
        return $this->client->getBytes('api/v1/documents/compare/'.rawurlencode($id).'/file?side='.rawurlencode($side));
    }

    public function editStatus(string $id): DocumentToolRun
    {
        return DocumentToolRun::fromAnswer($this->client->getJson('api/v1/documents/edit/'.rawurlencode($id)));
    }

    /** @return array{bytes: string, content_type: string, filename: ?string} */
    public function editFile(string $id): array
    {
        return $this->client->getBytes('api/v1/documents/edit/'.rawurlencode($id).'/file');
    }

    /**
     * A letter from a template (1.102.0): cover_letter, reference_letter, letter_of_explanation, submission_letter,
     * generic_letter, as `pdf` or an editable `docx`. Give `$fields` (sender, recipient, date, references, subject,
     * greeting, paragraphs, closing, signer, enclosures), or `$draft` (the letter as written: ONE AI call lays it onto
     * the template, and any `$fields` given still win). Branding is the caller's letterhead: name, lines, and logo as
     * raw image bytes. There is never a signature image: the letter leaves a line to sign. Queued: poll generateStatus().
     *
     * @param  array<string, mixed>  $fields
     * @param  array{name?: string, lines?: list<string>, logo?: string}  $branding
     */
    public function generate(string $template, string $format, array $fields = [], ?string $draft = null, array $branding = [], string $paper = 'letter'): DocumentToolRun
    {
        if (isset($branding['logo'])) {
            $branding['logo'] = base64_encode($branding['logo']);
        }

        return DocumentToolRun::fromAnswer($this->client->postJson('api/v1/documents/generate', array_filter([
            'template' => $template, 'format' => $format, 'fields' => $fields === [] ? null : $fields,
            'draft' => $draft, 'branding' => $branding === [] ? null : $branding, 'paper' => $paper,
        ], fn ($v) => $v !== null)));
    }

    public function generateStatus(string $id): DocumentToolRun
    {
        return DocumentToolRun::fromAnswer($this->client->getJson('api/v1/documents/generate/'.rawurlencode($id)));
    }

    /** @return array{bytes: string, content_type: string, filename: ?string} */
    public function generateFile(string $id): array
    {
        return $this->client->getBytes('api/v1/documents/generate/'.rawurlencode($id).'/file');
    }

    /**
     * PDFs put together from pages (1.116.0): join, split, reorder, turn, leave out, make smaller. No AI. One PDF for each
     * output. A signed, locked or government form file fails with the reason. Queued: poll pagesStatus(); its
     * `metadata.outputs` has each one's name, pages, bytes and `fits` (false: as small as it stays readable, and still
     * over `$maxBytes`). For a screen a person arranges pages on, mount `PageToolRoutes` instead.
     *
     * @param  list<array{name: string, bytes: string}>  $files  1 to 20 PDFs or photos, 40 MB together
     * @param  list<array{name?: string, pages: list<array{file: int, page: int, rotate?: int}>}>  $outputs  `file` from 0, `page` from 1
     */
    public function pages(array $files, array $outputs, ?int $maxBytes = null): DocumentToolRun
    {
        $parts = array_map(fn ($f) => ['name' => 'files[]', 'contents' => $f['bytes'], 'filename' => $f['name'] !== '' ? $f['name'] : 'document'], array_values($files));
        $parts[] = ['name' => 'outputs', 'contents' => (string) json_encode(array_values($outputs), JSON_UNESCAPED_UNICODE)];
        if ($maxBytes !== null) {
            $parts[] = ['name' => 'max_bytes', 'contents' => (string) $maxBytes];
        }

        return DocumentToolRun::fromAnswer($this->client->postMultipart('api/v1/documents/pages', $parts, 120));
    }

    public function pagesStatus(string $id): DocumentToolRun
    {
        return DocumentToolRun::fromAnswer($this->client->getJson('api/v1/documents/pages/'.rawurlencode($id)));
    }

    /** @return array{bytes: string, content_type: string, filename: ?string} */
    public function pagesFile(string $id, int $output = 0): array
    {
        return $this->client->getBytes('api/v1/documents/pages/'.rawurlencode($id).'/file?output='.$output);
    }

    /**
     * Where each document starts in one scan of several papers (1.124.0). A model looks at the pages; code puts every page
     * in exactly one document. Only a proposal: a person confirms it, and pages() cuts. Only call it because a person asked.
     * Queued: poll sortScanStatus(). For a screen, mount `Laravel\PageTools\ScanSortingRoutes`.
     *
     * @param  list<string>  $expected  papers waited for, so a document can be matched to one; the answer uses these words
     * @param  list<string>  $people  whose the papers may be
     * @param  list<?string>  $about  what each of `$expected` asks for, in the same order (1.130.0): "Bank statements or pay
     *                               stubs" lets a payslip be matched to "Proof of funds". Cut to 300 characters
     *
     * @throws AiPausedException while your product has paid AI paused: there is nothing to sort by without it
     */
    public function sortScan(string $pdf, string $filename, array $expected = [], array $people = [], array $about = []): SortedScan
    {
        if (($reason = AiClient::pausedReason()) !== null) {
            throw new AiPausedException($reason);
        }
        $parts = [['name' => 'file', 'contents' => $pdf, 'filename' => $filename !== '' ? $filename : 'scan.pdf']];
        $about = array_map(fn ($said) => mb_substr((string) $said, 0, 300), $about);
        foreach (['expected' => $expected, 'people' => $people, 'expected_about' => $about] as $field => $words) {
            foreach (array_values($words) as $said) {
                $parts[] = ['name' => $field.'[]', 'contents' => (string) $said];
            }
        }

        return SortedScan::fromAnswer($this->client->postMultipart('api/v1/documents/sort-scan', $parts, 60));
    }

    public function sortScanStatus(string $id): SortedScan
    {
        return SortedScan::fromAnswer($this->client->getJson('api/v1/documents/sort-scan/'.rawurlencode($id)));
    }

    /**
     * A spreadsheet of people read as rows (1.132.0): .xlsx or .csv. Code reads the cells; a model matches the columns to
     * `$wanted` and is told only their names and what a cell looks like, never a cell. Only because a person brought it.
     * Queued: poll tableStatus(). For a screen, mount `Laravel\BulkLetters\BulkLetterRoutes`.
     *
     * @param  list<string>  $wanted  what is needed from each row, in words: "Email address", "Start date (a date)"
     */
    public function table(string $bytes, string $filename, array $wanted = []): ReadTable
    {
        $parts = [['name' => 'file', 'contents' => $bytes, 'filename' => $filename !== '' ? $filename : 'people.csv']];
        foreach (array_values($wanted) as $said) {
            $parts[] = ['name' => 'wanted[]', 'contents' => mb_substr((string) $said, 0, 300)];
        }

        return ReadTable::fromAnswer($this->client->postMultipart('api/v1/documents/table', $parts, 60));
    }

    public function tableStatus(string $id): ReadTable
    {
        return ReadTable::fromAnswer($this->client->getJson('api/v1/documents/table/'.rawurlencode($id)));
    }

    /**
     * Loose pages put in reading order (1.129.0). Printed page numbers are ordered by code; a model reads what is less
     * plain. Only a proposal: a person looks at it, and pages() makes the PDF. Only call it because a person asked.
     * Queued: poll orderPagesStatus(). For a screen, mount `Laravel\PageTools\PageOrderingRoutes`.
     *
     * @param  list<array{name: string, bytes: string}>  $files  1 to 20 PDFs or photos, 40 MB together
     * @param  list<array{file: int, page: int, rotate?: int}>  $pages  2 to 60, as they stand now; `file` from 0, `page` from 1
     *
     * @throws AiPausedException while your product has paid AI paused
     */
    public function orderPages(array $files, array $pages): OrderedPages
    {
        if (($reason = AiClient::pausedReason()) !== null) {
            throw new AiPausedException($reason);
        }
        $parts = array_map(fn ($f) => ['name' => 'files[]', 'contents' => $f['bytes'], 'filename' => $f['name'] !== '' ? $f['name'] : 'document'], array_values($files));
        $parts[] = ['name' => 'pages', 'contents' => (string) json_encode(array_values($pages))];

        return OrderedPages::fromAnswer($this->client->postMultipart('api/v1/documents/order-pages', $parts, 120));
    }

    public function orderPagesStatus(string $id): OrderedPages
    {
        return OrderedPages::fromAnswer($this->client->getJson('api/v1/documents/order-pages/'.rawurlencode($id)));
    }

    /**
     * A phone photo of a paper as a clean page (1.116.0): cut to the paper, straight, evenly lit. A model is asked where the
     * paper is only when that is not plain to see; not sure, and the photo is kept whole (`metadata.cropped` false).
     * JPEG, PNG, WebP or HEIC. Queued: poll tidyPhotoStatus().
     */
    public function tidyPhoto(string $bytes, string $filename): DocumentToolRun
    {
        return $this->lookedAt('photo', $bytes, $filename);
    }

    public function tidyPhotoStatus(string $id): DocumentToolRun
    {
        return DocumentToolRun::fromAnswer($this->client->getJson('api/v1/documents/photo/'.rawurlencode($id)));
    }

    /** @return array{bytes: string, content_type: string, filename: ?string} */
    public function tidyPhotoFile(string $id): array
    {
        return $this->client->getBytes('api/v1/documents/photo/'.rawurlencode($id).'/file');
    }

    /**
     * Whether a PDF or photo can be read (1.116.0). `metadata`: verdict (good, look, poor), problems, and the pages they are
     * on. ⚠ It advises, it never refuses: the only copy of a paper may be a bad one. To check what people upload, use
     * `CheckDocumentQualityJob`, which keeps the answer beside the document. Queued: poll qualityStatus().
     */
    public function quality(string $bytes, string $filename): DocumentToolRun
    {
        return $this->lookedAt('quality', $bytes, $filename);
    }

    public function qualityStatus(string $id): DocumentToolRun
    {
        return DocumentToolRun::fromAnswer($this->client->getJson('api/v1/documents/quality/'.rawurlencode($id)));
    }

    /**
     * A page of your own words with places to fill in and sign (1.127.0): a declaration, a consent. No AI, nothing stored.
     * Its blanks have the shape a checked fillable document has, so `Laravel\Fillable` and ai-ui's `/fillable` take them.
     *
     * @param  array{title: string, paragraphs: list<string>, fields: list<array{id: string, label: string, type: string, role?: string, required?: bool}>, footer?: string, paper?: string}  $statement
     * @return array{pdf: string, pages: list<array{width: float, height: float}>, blanks: list<array<string, mixed>>} `pdf` as bytes
     */
    public function statement(array $statement): array
    {
        $answer = $this->client->postJson('api/v1/documents/statement', $statement);

        return ['pdf' => FilledDocument::fromAnswer($answer)->pdf, 'pages' => (array) $answer['pages'], 'blanks' => (array) $answer['blanks']];
    }

    /** The words of a PDF as a Word file, to be corrected (1.127.0). No AI, nothing stored. A picture of words gives none. */
    public function asWord(string $pdf): string
    {
        return (string) base64_decode((string) ($this->client->postMultipart('api/v1/documents/as-word',
            [['name' => 'file', 'contents' => $pdf, 'filename' => 'document.pdf']], 90)['docx'] ?? ''), true);
    }

    /**
     * Whole PDFs and photos one after another as one PDF TO READ (1.127.0). No AI, nothing stored, answered at once. Form
     * answers and signatures are printed where they stand, so a digital signature is only a picture in it: keep the
     * files themselves (`signed` and `forms` name them). To choose, turn or leave out pages, use pages().
     *
     * With titles (1.135.0) each file is called that in the bookmarks, and a file lost on the way is refused instead of
     * missing from the result. Always give them for a package somebody files.
     *
     * @param  list<array{name: string, bytes: string, title?: ?string}>  $files  1 to 60, 40 MB together
     */
    public function whole(array $files): FilledDocument
    {
        $files = array_values($files);
        $parts = array_map(fn ($f) => ['name' => 'files[]', 'contents' => $f['bytes'], 'filename' => $f['name'] !== '' ? $f['name'] : 'document'], $files);
        $titles = array_map(fn ($f) => isset($f['title']) ? mb_substr((string) $f['title'], 0, 300) : null, $files);
        if (array_filter($titles, fn ($t) => $t !== null) !== []) {
            $parts[] = ['name' => 'titles', 'contents' => (string) json_encode($titles, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)];
        }

        return FilledDocument::fromAnswer($this->client->postMultipart('api/v1/documents/whole', $parts, 180));
    }

    /**
     * One file made to fit a size, still what it was (1.135.0): a PDF keeps its form answers and bookmarks, a photo comes back
     * as a JPEG. No AI. Its `metadata`: format (pdf, jpg), pages, original_bytes, bytes, fits (false: as small as it stays
     * readable, and still over). A signed, locked or government form file fails with the reason. Queued: poll smallerStatus().
     */
    public function smaller(string $bytes, string $filename, int $maxBytes): DocumentToolRun
    {
        return DocumentToolRun::fromAnswer($this->client->postMultipart('api/v1/documents/smaller', [
            ['name' => 'file', 'contents' => $bytes, 'filename' => $filename !== '' ? $filename : 'document'],
            ['name' => 'max_bytes', 'contents' => (string) $maxBytes],
        ], 120));
    }

    public function smallerStatus(string $id): DocumentToolRun
    {
        return DocumentToolRun::fromAnswer($this->client->getJson('api/v1/documents/smaller/'.rawurlencode($id)));
    }

    /** @return array{bytes: string, content_type: string, filename: ?string} */
    public function smallerFile(string $id): array
    {
        return $this->client->getBytes('api/v1/documents/smaller/'.rawurlencode($id).'/file');
    }

    /** smaller(), then the answer. ⚠ FROM A QUEUED JOB ONLY, as readAndWait(). Still pending after `$seconds`: as it is. */
    public function smallerAndWait(string $bytes, string $filename, int $maxBytes, int $seconds = 300): DocumentToolRun
    {
        $run = $this->smaller($bytes, $filename, $maxBytes);
        for ($until = microtime(true) + $seconds; $run->isPending() && microtime(true) < $until;) {
            usleep(1_500_000);
            $run = $this->smallerStatus($run->id);
        }

        return $run;
    }

    /**
     * A seal inside a finished PDF (1.116.0): any reader then says whether the file changed since. No AI, answered at once.
     * Null when ai-service has no certificate to seal with: say so, never call that file sealed.
     */
    public function seal(string $pdf, string $reason = ''): ?FilledDocument
    {
        try {
            return FilledDocument::fromAnswer($this->client->postMultipart('api/v1/documents/seal', [
                ['name' => 'file', 'contents' => $pdf, 'filename' => 'document.pdf'],
                ['name' => 'reason', 'contents' => $reason],
            ], 60));
        } catch (AiRequestRefusedException $e) {
            if ($e->errorCode === 'no_certificate') {
                return null;
            }

            throw $e;
        }
    }

    /**
     * Whether a PDF somebody brings is sealed, unchanged since, and sealed by us.
     *
     * @return array{sealed: bool, unchanged: ?bool, ours: ?bool, by: ?string, at: ?string}
     */
    public function checkSeal(string $pdf): array
    {
        $a = $this->client->postMultipart('api/v1/documents/seal/check', [['name' => 'file', 'contents' => $pdf, 'filename' => 'document.pdf']], 60);

        return ['sealed' => (bool) ($a['sealed'] ?? false), 'unchanged' => $a['unchanged'] ?? null, 'ours' => $a['ours'] ?? null,
            'by' => $a['by'] ?? null, 'at' => $a['at'] ?? null];
    }

    /**
     * What a government PDF form asks, and what it holds for the ids given (1.139.0). Adobe's dynamic forms too, whose
     * pages no other reader can open. No AI, answered at once, and ai-service stores nothing.
     *
     * An answer without its parts is refused rather than read as "this form asks nothing".
     *
     * @param  ?list<string>  $values  field ids to read back; null = only what the form asks
     * @return array{dynamic: bool,
     *     fields: list<array{field_id: string, type: string}>,
     *     sections: list<array{key: string, caption: string, fields: list<array{field_id: string, type: string, caption: string}>}>,
     *     questions: list<array{field_id: string, label: string, spoken: string, type: string, options: ?list<array{value: string, label: string}>, required: bool, page: string}>,
     *     validated: ?bool,
     *     values: ?array<string, ?string>}  `validated` (1.143.0): whether Validate was pressed in Adobe and passed, for a
     *     form that carries that mark; null = this file cannot say, which is NOT "it was not"
     */
    public function readForm(string $pdf, ?array $values = null): array
    {
        $parts = [['name' => 'file', 'contents' => $pdf, 'filename' => 'form.pdf']];
        if ($values !== null) {
            $parts[] = ['name' => 'values', 'contents' => json_encode(array_values($values), JSON_THROW_ON_ERROR)];
        }
        $a = $this->client->postMultipart('api/v1/documents/form/read', $parts, 60);
        foreach (['fields', 'sections', 'questions', ...($values !== null ? ['values'] : [])] as $part) {
            if (! is_array($a[$part] ?? null)) {
                throw new \UnexpectedValueException("ai-service's form reading came without its {$part}.");
            }
        }

        return ['dynamic' => (bool) ($a['dynamic'] ?? false), 'fields' => $a['fields'], 'sections' => $a['sections'],
            'questions' => $a['questions'], 'validated' => isset($a['validated']) ? (bool) $a['validated'] : null, 'values' => $values === null ? null : $a['values']];
    }

    /**
     * Answers written into a government PDF form (1.140.0): Adobe's dynamic forms, and the PDF's own boxes where there are
     * any. No AI, answered at once, and ai-service stores neither the form nor the answers.
     *
     * ⚠ Read the lists: the form comes back even when some answers did not go in.
     * `nowhere`: the form has no such box. `notAChoice`: none of that list's answers, so it was not written. `tooLong`:
     * written whole, but the end of it cannot be read on the page.
     *
     * @param  array<string, ?string>  $values  field id => answer; null or "" empties the box
     * @return array{pdf: string, written: list<string>, nowhere: list<string>, notAChoice: list<string>, tooLong: list<string>}
     */
    public function fillForm(string $pdf, array $values): array
    {
        return $this->filledForm('fill', $pdf, $values);
    }

    /**
     * The same, signed and final (1.141.0): the answers and the drawn signatures are the page, and nobody can type in it any
     * more. A form with a barcode is REFUSED (an AiException says so): made final it would be destroyed. So is a signature whose
     * box the form does not have: the file would look finished, and be unsigned.
     *
     * A form only Adobe draws ("Please wait..." in anything else) comes back as ordinary pages that open anywhere (1.148.0),
     * with `pages`: the page each box came to stand on, from 1. It moves with the answers. `pages` is empty for any other form.
     * `places` (1.149.0) is where: page and rect as fillPlaces() takes them, so that a second person can sign the very copy the
     * first one signed, which has no boxes any more.
     * With no values and no signatures this is a plain copy to read, attach or print. The form itself is untouched.
     *
     * @param  array<string, ?string>  $values
     * @param  array<string, string>  $signatures  field id => a picture's bytes (PNG or JPEG)
     * @return array{pdf: string, written: list<string>, nowhere: list<string>, notAChoice: list<string>, tooLong: list<string>, pages: array<string, int>, places: array<string, array{page: int, rect: list<float>}>}
     */
    public function finishForm(string $pdf, array $values, array $signatures = []): array
    {
        $more = [['name' => 'signed', 'contents' => json_encode(array_map('strval', array_keys($signatures)), JSON_THROW_ON_ERROR)]];
        foreach (array_values($signatures) as $n => $picture) {
            $more[] = ['name' => 'signatures[]', 'contents' => $picture, 'filename' => "signature{$n}.png"];
        }

        return $this->filledForm('finish', $pdf, $values, $more);
    }

    /**
     * A government form checked by its OWN rules (1.142.0): the scripts behind its Validate button, run by ai-service, and
     * every problem they find at once, in the form's own words. No AI, answered at once, nothing stored.
     *
     * ⚠ It is a check, not the validation the government asks for: it makes no barcode and marks nothing. Say so where you
     * show it. NULL: the form carries no rules of its own, which is NOT "nothing is wrong".
     *
     * @return null|array{complete: bool, validated: bool,
     *     problems: list<array{field_id: string, kind: string, label: string, place: string, question: string, said: list<string>}>}
     *     `validated`: the copy says somebody has already pressed Validate in Adobe and passed. `kind`: missing | wrong
     */
    public function checkForm(string $pdf): ?array
    {
        $a = $this->client->postMultipart('api/v1/documents/form/check', [['name' => 'file', 'contents' => $pdf, 'filename' => 'form.pdf']], 90);
        if (($a['has_rules'] ?? null) === false) {
            return null;
        }
        if (! is_bool($a['complete'] ?? null) || ! is_array($a['problems'] ?? null) || $a['complete'] !== ($a['problems'] === [])) {
            throw new \UnexpectedValueException("ai-service's form check came without its answer.");
        }

        return ['complete' => $a['complete'], 'validated' => ($a['validated'] ?? false) === true, 'problems' => $a['problems']];
    }

    /**
     * A copy of a government form for a PREVIEW to draw (1.146.0), with what only the form's own scripts would show: a
     * Canadian phone number under its tick, and a town by its name. No AI, answered at once, nothing stored.
     *
     * ⚠ To look at and throw away. It no longer carries the government's certification, so never file, store or send it.
     */
    public function formToLookAt(string $pdf): string
    {
        $a = $this->client->postMultipart('api/v1/documents/form/look', [['name' => 'file', 'contents' => $pdf, 'filename' => 'form.pdf']], 60);
        $copy = base64_decode((string) ($a['file'] ?? ''), true);
        if ($copy === false || ! str_starts_with($copy, '%PDF')) {
            throw new \UnexpectedValueException("ai-service's copy of the form came without its PDF.");
        }

        return $copy;
    }

    private function filledForm(string $how, string $pdf, array $values, array $more = []): array
    {
        $a = $this->client->postMultipart('api/v1/documents/form/'.$how, [
            ['name' => 'file', 'contents' => $pdf, 'filename' => 'form.pdf'],
            ['name' => 'values', 'contents' => json_encode((object) $values, JSON_THROW_ON_ERROR)],
            ...$more,
        ], 90);
        $made = base64_decode((string) ($a['file'] ?? ''), true);
        if ($made === false || ! str_starts_with($made, '%PDF')) {
            throw new \UnexpectedValueException("ai-service's filled form came without its PDF.");
        }
        foreach (['written', 'nowhere', 'not_a_choice', 'too_long'] as $part) {
            if (! is_array($a[$part] ?? null)) {
                throw new \UnexpectedValueException("ai-service's filled form came without its {$part}.");
            }
        }

        return ['pdf' => $made, 'written' => $a['written'], 'nowhere' => $a['nowhere'], 'notAChoice' => $a['not_a_choice'], 'tooLong' => $a['too_long']]
            + ($how === 'finish' ? [
                'pages' => is_array($a['pages'] ?? null) ? array_map(intval(...), $a['pages']) : [],
                'places' => array_map(fn (array $at) => ['page' => (int) $at[0] - 1, 'rect' => array_map(floatval(...), array_slice($at, 1, 4))], is_array($a['places'] ?? null) ? $a['places'] : []),
            ] : []);
    }

    /** Measured first; a model only settles a doubt, and never while the product has paused paid AI. */
    private function lookedAt(string $tool, string $bytes, string $filename): DocumentToolRun
    {
        return DocumentToolRun::fromAnswer($this->client->postMultipart('api/v1/documents/'.$tool, [
            ['name' => 'file', 'contents' => $bytes, 'filename' => $filename !== '' ? $filename : 'document'],
            ['name' => 'look', 'contents' => AiClient::pausedReason() === null ? 'auto' : 'never'],
        ], 60));
    }
}
