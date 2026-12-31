<?php

namespace Shirahcan\AiClient;

use Shirahcan\AiClient\Exceptions\AiUnavailableException;

/**
 * A logo, photo or other picture on a document, or one made ready to go on it (1.153.0).
 *
 * `width` and `height` are its real dots: over how many inches it is printed says how sharp it looks (under about 150 dots
 * an inch looks soft). `clear` means it has no background of its own. Where it stands (`page`, `pages`, `rect` in points as a
 * reader sees the page, `how`) is there only for one findPictures() found; one takePicture() took says `rect` and `how`.
 */
final class PagePicture
{
    /**
     * @param  string  $bytes  a PNG or a JPEG
     * @param  list<int>  $pages  every page it stands on at the same place, counted from 0
     * @param  list<float>  $rect
     * @param  ?string  $how  image | drawing | scan: placePictures() needs it to take the picture off
     * @param  bool  $cleared  its paper was asked to be taken away, and could be
     */
    public function __construct(
        public readonly string $bytes,
        public readonly string $mime,
        public readonly string $sha256,
        public readonly int $width,
        public readonly int $height,
        public readonly bool $clear = false,
        public readonly bool $cleared = false,
        public readonly ?string $id = null,
        public readonly ?int $page = null,
        public readonly array $pages = [],
        public readonly array $rect = [],
        public readonly ?string $how = null,
    ) {}

    public static function fromAnswer(array $a): self
    {
        $bytes = base64_decode((string) ($a['image'] ?? ''), true);
        if ($bytes === false || $bytes === '' || ! hash_equals(hash('sha256', $bytes), (string) ($a['sha256'] ?? ''))) {
            throw new AiUnavailableException('The picture did not arrive whole. Try again.');
        }

        return new self($bytes, (string) ($a['mime'] ?? 'image/png'), (string) $a['sha256'], (int) ($a['width'] ?? 0), (int) ($a['height'] ?? 0),
            (bool) ($a['clear'] ?? false), (bool) ($a['cleared'] ?? false), isset($a['id']) ? (string) $a['id'] : null, isset($a['page']) ? (int) $a['page'] : null,
            array_map(intval(...), array_values((array) ($a['pages'] ?? []))), array_map(floatval(...), array_values((array) ($a['rect'] ?? []))),
            isset($a['how']) ? (string) $a['how'] : null);
    }

    public function filename(string $name = 'picture'): string
    {
        return $name.($this->mime === 'image/jpeg' ? '.jpg' : '.png');
    }
}
