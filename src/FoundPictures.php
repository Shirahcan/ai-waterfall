<?php

namespace Shirahcan\AiClient;

/** The pages of a prepared PDF and the pictures they carry (1.153.1). */
final class FoundPictures
{
    /**
     * @param  list<array{width: float, height: float}>  $pages  each page in points, as a reader sees it
     * @param  list<PagePicture>  $pictures
     */
    public function __construct(public readonly array $pages, public readonly array $pictures) {}

    public static function fromAnswer(array $a): self
    {
        return new self(array_map(fn (array $p) => ['width' => (float) $p['width'], 'height' => (float) $p['height']], array_values((array) ($a['sizes'] ?? []))),
            array_map(PagePicture::fromAnswer(...), array_values((array) ($a['pictures'] ?? []))));
    }
}
