<?php

namespace Shirahcan\AiClient\Laravel\TranslationPacks;

/** What only the product knows: the rule its admins keep, its emails, and the address of the translator's page. Bind one. */
interface TranslationPackHost
{
    /**
     * The rule for this subject as {@see TranslationRule::fromArray} takes it; null when none is set, and then nothing
     * can be asked for. Never a default of your own: a wrong rule costs somebody their application.
     *
     * @return ?array<string, mixed>
     */
    public function rule(string $subjectRef): ?array;

    /** The page a translator opens, with no account. */
    public function url(string $token): string;

    /** Who is asking, as the translator should read it: the person and their firm, never an account id. */
    public function askedBy(TranslationPack $pack): string;

    /**
     * Tell somebody something, by email or notice. `$what`:
     *   to the translator   invite (link), reminder (link), again (link, note), code (code, minutes), cancelled
     *   to who asked        returned, declined (reason)
     * Called after the change is saved. Throwing is reported and never undoes it, except `code`: nobody can go on without it.
     *
     * @param  array<string, string>  $with
     */
    public function tell(string $what, TranslationPack $pack, array $with = []): void;
}
