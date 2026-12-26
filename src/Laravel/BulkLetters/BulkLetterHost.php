<?php

namespace Shirahcan\AiClient\Laravel\BulkLetters;

use DateTimeInterface;
use Shirahcan\AiClient\Laravel\Fillable\Models\FillableVersion;

/** What only the product knows: its templates, its people, the facts it holds, and who is asking (1.132.0). Bind one. */
interface BulkLetterHost
{
    /** @return list<array{id: string, name: string, about?: ?string}> the saved documents this person may use here */
    public function templates(string $subjectRef, string $askedBy): array;

    /** The version a letter would be made from now; abort with a 404 for one they may not use here. */
    public function version(string $subjectRef, string $askedBy, string $templateId): FillableVersion;

    /**
     * Which part of the document is whose by default: `me` the one asking, `each` the person each copy is for. Null when
     * the document has no such part.
     *
     * @return array{me: ?string, each: ?string}
     */
    public function parts(FillableVersion $version): array;

    /** @return list<array{ref: string, name: string, email: ?string, about?: ?string}> who can be chosen here, without a spreadsheet */
    public function people(string $subjectRef): array;

    /**
     * What the product already knows for these blanks: with no person, what is the same for everybody; with one, what is
     * their own. Unknown is left out, never guessed.
     *
     * @param  list<array<string, mixed>>  $blanks
     * @return array<string, mixed> blank id => value
     */
    public function answers(string $subjectRef, string $askedBy, array $blanks, ?string $personRef): array;

    /** The one asking, as they sign. @return array{name: string, email: ?string, person_ref: ?string} */
    public function me(string $askedBy): array;

    /**
     * The signature this person saved, as a signature blank takes it, or null. ⚠ Only ever THEIR OWN: null for anybody
     * whose name does not belong in this document's place.
     *
     * @return array{image: string}|array{typed: string}|null
     */
    public function mark(string $subjectRef, string $askedBy): ?array;

    /** The end of the last day to finish, by the product's clock. */
    public function endOf(string $day): DateTimeInterface;
}
