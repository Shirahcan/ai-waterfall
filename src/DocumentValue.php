<?php

namespace Shirahcan\AiClient;

/** One fact read out of a document, with where it was read and what code made of it (1.113.0). */
final class DocumentValue
{
    /** Its words are on the page, and carry its figures. */
    public const QUOTED = 'quoted';

    /** From a passport's machine-readable lines, whose own check digits are right. */
    public const MACHINE_LINES = 'machine_lines';

    /** Read from a picture, and code could not see it there. */
    public const UNCONFIRMED = 'unconfirmed';

    /**
     * @param  string  $sure  high, medium or low
     * @param  ?string  $or  the other date the printed words could mean (03/04/2025)
     * @param  string|int|float|bool|array|null  $printed  what the page seems to say, when the machine-readable lines say otherwise
     */
    public function __construct(
        public readonly string|int|float|bool|array $value,
        public readonly ?int $page = null,
        public readonly string $words = '',
        public readonly string $sure = 'low',
        public readonly string $check = self::UNCONFIRMED,
        public readonly ?string $or = null,
        public readonly string|int|float|bool|array|null $printed = null,
    ) {}

    public static function fromAnswer(array $a): ?self
    {
        return isset($a['value']) ? new self($a['value'], isset($a['page']) ? (int) $a['page'] : null, (string) ($a['words'] ?? ''),
            (string) ($a['sure'] ?? 'low'), (string) ($a['check'] ?? self::UNCONFIRMED), $a['or'] ?? null, $a['printed'] ?? null) : null;
    }

    public function needsALook(): bool
    {
        return $this->check === self::UNCONFIRMED || $this->sure === 'low' || $this->or !== null || $this->printed !== null;
    }

    /**
     * How far to trust it, 0 to 1, for a caller that keeps a number (1.113.1). From what code could check, never the
     * model's own number: a printed or machine-read fact is high, one nobody could confirm is not, and a date that
     * could be read two ways, or one the page disagrees with, is never above a half.
     */
    public function confidence(): float
    {
        $sure = ['high' => 0.95, 'medium' => 0.8][$this->sure] ?? 0.45;
        $sure = $this->check === self::UNCONFIRMED ? min($sure, 0.7) : $sure;

        return $this->or !== null || $this->printed !== null ? min($sure, 0.5) : $sure;
    }
}
