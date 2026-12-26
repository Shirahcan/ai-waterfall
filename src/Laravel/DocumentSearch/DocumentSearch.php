<?php

namespace Shirahcan\AiClient\Laravel\DocumentSearch;

use Shirahcan\AiClient\AiClient;

/**
 * "Which document has the employer's address?" Looks through the files a product names, and no others.
 *
 * ⚠ `$files` IS YOUR PERMISSION CHECK: pass only what THIS reader may open. A result, a "still being read" and a "could not
 * be read" each name a file, so any other would tell them it exists.
 *
 * How it works on encrypted words: they are opened one document at a time, in memory, and looked through. Nothing that could
 * be searched is stored in the clear, and what was typed is kept nowhere.
 */
final class DocumentSearch
{
    /** Pages named for one document; `more` says how many others there are. */
    public const PAGES = 5;

    public const RESULTS = 50;

    public function __construct(private readonly DocumentTexts $texts) {}

    /**
     * Files nobody has read yet are sent to be read, and named in `reading`: ask again until it is empty. `$read` false
     * only looks through what is there already.
     *
     * @param  array<string, string>  $files  ref => the name it is shown under
     * @return array{results: list<array{ref: string, name: string, named: bool, pages: list<array{page: int, pieces: list<array{text: string, hit: bool}>, words: list<string>, picture: bool}>, more: int}>,
     *               partly: bool, reading: list<string>, unread: list<array{ref: string, name: string, pages: ?int, file: bool}>, files: int, asked: bool}
     *         `partly`: no page has all of it, these have some. `unread`: `pages` of it nobody could read, or null for all
     *         of it; `file`: the file itself is at fault. `asked`: false when nothing that can be looked for was typed
     */
    public function find(array $files, string $typed, bool $read = true): array
    {
        $finder = WordFinder::for($typed);
        $empty = ['results' => [], 'partly' => false, 'reading' => [], 'unread' => [], 'files' => count($files), 'asked' => $finder !== null];
        if ($finder === null || $files === []) {
            return $empty;
        }
        $refs = array_map(strval(...), array_keys($files));
        if ($read) {
            $this->read($refs);
        }
        $standing = $this->texts->standing($refs);
        [$reading, $unread, $open] = [[], [], []];
        foreach ($refs as $ref) {
            $is = $standing[$ref] ?? null;
            if ($is === null || $is['status'] === DocumentTexts::READING) {
                $reading[] = $ref;
            } elseif ($is['unread'] > 0 || ! $is['has_words']) {
                $unread[] = ['ref' => $ref, 'name' => $files[$ref], 'pages' => $is['has_words'] ? $is['unread'] : null,
                    'file' => $is['status'] === DocumentTexts::UNREADABLE];
            }
            if ($is !== null && $is['has_words']) {
                $open[] = $ref;
            }
        }

        [$found, $most] = [[], 0];
        foreach ($this->texts->pages($open) as $ref => $pages) {
            foreach ($pages as $page) {
                $hit = $page['text'] === '' ? null : $finder->on($page['text']);
                if ($hit !== null) {
                    $found[$ref][] = $hit + ['page' => $page['page'], 'picture' => $page['read'] === 'picture'];
                    $most = max($most, $hit['found']);
                }
            }
        }
        // A page with all of it hides the pages with some; one word of three is no answer to anything.
        $least = max($most, (int) ceil($finder->size() / 2));
        $results = [];
        foreach ($files as $ref => $name) {
            $ref = (string) $ref;
            $pages = array_values(array_filter($found[$ref] ?? [], fn ($h) => $h['found'] >= $least));
            $named = ($finder->on($name)['found'] ?? 0) === $finder->size();
            if ($pages === [] && ! $named) {
                continue;
            }
            usort($pages, fn ($a, $b) => [$a['close'], $a['page']] <=> [$b['close'], $b['page']]);
            $results[] = ['ref' => $ref, 'name' => $name, 'named' => $named, 'close' => $pages[0]['close'] ?? 0,
                'pages' => array_map(fn ($h) => array_intersect_key($h, ['page' => 1, 'pieces' => 1, 'words' => 1, 'picture' => 1]), array_slice($pages, 0, self::PAGES)),
                'more' => max(0, count($pages) - self::PAGES)];
        }
        usort($results, fn ($a, $b) => [! $a['named'], $a['close']] <=> [! $b['named'], $b['close']]);
        $partly = $most > 0 && $most < $finder->size() && array_filter($results, fn ($r) => $r['pages'] !== []) !== [];

        return ['results' => array_map(fn ($r) => array_diff_key($r, ['close' => 1]), array_slice($results, 0, self::RESULTS)),
            'partly' => $partly, 'reading' => $reading, 'unread' => $unread] + $empty;
    }

    /** Send what nobody has read yet to be read. Only because a person searches: never from a timer. @param  list<string>  $refs */
    public function read(array $refs): void
    {
        $withAi = AiClient::pausedReason() === null;  // asked here: a queued job does not know whose session it was
        foreach ($refs as $ref) {
            $reading = $this->texts->begin($ref, $withAi);
            if ($reading !== null) {
                ReadDocumentWordsJob::dispatch($ref, $reading, $withAi)->afterCommit();
            }
        }
    }
}
