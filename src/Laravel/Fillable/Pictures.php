<?php

namespace Shirahcan\AiClient\Laravel\Fillable;

use RuntimeException;
use Shirahcan\AiClient\AiClient;
use Shirahcan\AiClient\FilledDocument;
use Shirahcan\AiClient\Laravel\Fillable\Models\FillableVersion;

/**
 * Logos and pictures a person put on a document: a letterhead logo, a badge, a banner (1.153.0; Portify plan
 * pictures-on-documents-2026-12-30).
 *
 * A picture: {id, ref, sha256, name, page, rect, on: this|first|every|rest, behind, opacity, width, height}. `ref` is your
 * own storage key ({@see FillableFiles}); the bytes are never kept in the record. One taken off the page the file came
 * with: {pages, rect, how}, as AiDocuments::findPictures() gave it.
 *
 * ⚠ THEY ARE SET INTO THE PAGES ONCE, when a person checks the document, so what is previewed, sent, signed and sealed is
 * one and the same file. The page WITHOUT them is kept beside it: every change starts from that one, never from a page that
 * already carries the last try. For a picture that differs on each copy use a blank of type `photo` instead.
 */
final class Pictures
{
    public const ON = ['this', 'first', 'every', 'rest'];

    public const HOW = ['image', 'drawing', 'scan'];

    public const MOST = 40;

    private const KEEP = ['id', 'ref', 'sha256', 'name', 'page', 'rect', 'on', 'behind', 'opacity', 'width', 'height'];

    public function __construct(private readonly FillableFiles $files) {}

    /**
     * What a person placed, made safe to freeze.
     *
     * @param  list<array{width: float, height: float}>  $pages
     * @return array{pictures: list<array<string, mixed>>, removed: list<array<string, mixed>>}
     *
     * @throws LayoutProblem naming every fault at once
     */
    public static function checked(array $pages, array $pictures, array $removed = []): array
    {
        $problems = $ids = $kept = $gone = [];
        if (count($pictures) > self::MOST) {
            $problems[] = 'A document takes up to '.self::MOST.' pictures.';
        }
        foreach ($pictures as $picture) {
            $name = trim((string) ($picture['name'] ?? '')) ?: 'A picture';
            $id = (string) ($picture['id'] ?? '');
            if ($id === '' || mb_strlen($id) > 60 || isset($ids[$id])) {
                $problems[] = "\"{$name}\" needs an id of its own.";
            }
            $ids[$id] = true;
            if (! is_string($picture['ref'] ?? null) || $picture['ref'] === '' || preg_match('/^[0-9a-f]{64}$/', (string) ($picture['sha256'] ?? '')) !== 1) {
                $problems[] = "\"{$name}\" is missing. Choose it again.";
            }
            $page = $picture['page'] ?? null;
            if (! is_int($page) || ! isset($pages[$page]) || ! Layout::onPage($picture['rect'] ?? null, $pages[$page])) {
                $problems[] = "\"{$name}\" is not on a page of this document.";
            }
            $opacity = $picture['opacity'] ?? 1;
            if (! in_array($picture['on'] ?? 'this', self::ON, true) || (! is_int($opacity) && ! is_float($opacity)) || $opacity < 0.05 || $opacity > 1) {
                $problems[] = "Say on which pages \"{$name}\" goes, and how strong it is.";
            }
            $kept[] = ['name' => mb_substr($name, 0, 120), 'on' => $picture['on'] ?? 'this', 'behind' => (bool) ($picture['behind'] ?? false), 'opacity' => $opacity]
                + array_intersect_key($picture, array_flip(self::KEEP));
        }
        foreach ($removed as $item) {
            $on = array_values(array_unique((array) ($item['pages'] ?? [])));
            $fits = $on !== [] && in_array($item['how'] ?? null, self::HOW, true)
                && array_filter($on, fn ($p) => ! is_int($p) || ! isset($pages[$p]) || ! Layout::onPage($item['rect'] ?? null, $pages[$p])) === [];
            $fits ? $gone[] = ['pages' => $on, 'rect' => array_values($item['rect']), 'how' => $item['how']] : $problems[] = 'A picture you took off is not on this document.';
        }
        if ($problems !== []) {
            throw new LayoutProblem(array_values(array_unique($problems)));
        }

        return ['pictures' => $kept, 'removed' => $gone];
    }

    /**
     * The document with them on it, for a preview or to keep. No AI, nothing stored.
     *
     * @param  string  $pdf  the pages WITHOUT them ({@see FillableVersion::base()})
     */
    public function onto(string $pdf, array $pictures, array $removed = []): FilledDocument
    {
        // Asked for only now: keeping a document without pictures needs no service at all.
        return app(AiClient::class)->documents()->placePictures($pdf, array_map(function (array $picture): array {
            $bytes = $this->files->get($picture['ref']);
            if ($bytes === null || ! hash_equals((string) $picture['sha256'], hash('sha256', $bytes))) {
                throw new RuntimeException("The stored picture \"{$picture['name']}\" is missing or is not the one that was chosen.");
            }

            return ['bytes' => $bytes] + array_intersect_key($picture, array_flip(['id', 'name', 'page', 'rect', 'on', 'behind', 'opacity']));
        }, array_values($pictures)), array_values($removed));
    }

    /**
     * What this owner used on earlier documents, newest first and each once, to offer again.
     *
     * @return list<array{ref: string, sha256: string, name: string, width: ?int, height: ?int, used_on: string}>
     */
    public function earlier(string $ownerRef, int $most = 24): array
    {
        $found = [];
        $versions = FillableVersion::query()->whereNotNull('pictures')->with('template:id,name')
            ->whereHas('template', fn ($q) => $q->where('owner_ref', $ownerRef))->latest('created_at')->limit(200)->get();
        foreach ($versions as $version) {
            foreach ($version->pictures ?? [] as $picture) {
                $found[$picture['sha256']] ??= ['ref' => $picture['ref'], 'sha256' => $picture['sha256'], 'name' => $picture['name'],
                    'width' => $picture['width'] ?? null, 'height' => $picture['height'] ?? null, 'used_on' => (string) $version->template->name];
            }
            if (count($found) >= $most) {
                break;
            }
        }

        return array_slice(array_values($found), 0, $most);
    }
}
