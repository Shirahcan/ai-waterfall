<?php

namespace Shirahcan\AiClient\Laravel\DocumentQuality;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * Can this upload be read, for EVERY upload (1.134.0): also one with no row of its own, and one sent before the person has
 * an account. {@see CheckUploads} is the middleware that uses it.
 *
 * A copy of the file waits on this machine under a random name until the check has taken it (a minute at most), then it is
 * gone. What the browser holds is a sealed pass to the answer, never the document or where it is.
 */
final class UploadChecks
{
    public const PREFIX = 'upload:';

    /** A copy nobody came for: the worker was down. */
    private const LEFT_BEHIND_SECONDS = 3600;

    public function __construct(private readonly DocumentQualities $store) {}

    /** Set a copy aside. Null: not something that can be blurred, too large, or it could not be kept. */
    public function hold(UploadedFile $file): ?string
    {
        if (! $file->isValid() || $file->getSize() > CheckDocumentQualityJob::MAX_BYTES) {
            return null;
        }
        $bytes = (string) file_get_contents($file->getRealPath());
        if (! CheckDocumentQualityJob::canBeChecked($bytes)) {
            return null;
        }
        $this->sweep();
        $ref = self::PREFIX.Str::lower(Str::random(40));
        File::ensureDirectoryExists(self::folder(), 0700);
        File::put(self::path($ref), $bytes);
        $this->store->arriving($bytes);

        return $ref;
    }

    /** The upload was accepted: check what was set aside. */
    public function ask(string $ref): void
    {
        $this->store->ask($ref);
    }

    /** @return array{bytes: string, name: string}|null null for a ref that is not ours, or whose copy has gone */
    public function bytes(string $ref): ?array
    {
        if (! self::owns($ref) || ! is_file(self::path($ref))) {
            return null;
        }

        // The person's own file name is never kept, so none is sent.
        return ['bytes' => (string) file_get_contents(self::path($ref)), 'name' => 'upload'];
    }

    public function release(string $ref): void
    {
        if (self::owns($ref)) {
            File::delete(self::path($ref));
        }
    }

    /** What the browser is given to ask about a document it has just sent. */
    public function pass(string $ref): string
    {
        return Crypt::encryptString('upload-check|'.$ref);
    }

    /**
     * The answers, by pass. Null: nothing (more) to say.
     *
     * @param  list<string>  $passes
     * @return array<string, array<string, mixed>|null>
     */
    public function answers(array $passes): array
    {
        $refs = [];
        foreach ($passes as $pass) {
            try {
                $opened = Crypt::decryptString($pass);
            } catch (DecryptException) {
                continue;
            }
            if (str_starts_with($opened, 'upload-check|')) {
                $refs[$pass] = substr($opened, 13);
            }
        }
        $notes = $this->store->notes(array_values($refs));

        $out = [];
        foreach ($passes as $pass) {
            $out[$pass] = $notes[$refs[$pass] ?? ''] ?? null;
        }

        return $out;
    }

    public static function owns(string $ref): bool
    {
        return preg_match('/^upload:[a-z0-9]{40}$/', $ref) === 1;
    }

    private function sweep(): void
    {
        if (! is_dir(self::folder())) {
            return;
        }
        foreach (File::files(self::folder()) as $file) {
            if ($file->getMTime() < time() - self::LEFT_BEHIND_SECONDS) {
                File::delete($file->getPathname());
            }
        }
        // This answer is the sender's; the stored document has its own (DocumentQualities::stored()). Kept a month, because
        // some files are stored only when an application is sent, days after they were chosen.
        DB::table(DocumentQualities::TABLE)->where('document_ref', 'like', self::PREFIX.'%')->where('updated_at', '<', now()->subDays(30))->delete();
    }

    private static function folder(): string
    {
        return storage_path('app/ai-upload-checks');
    }

    private static function path(string $ref): string
    {
        return self::folder().'/'.substr($ref, strlen(self::PREFIX));
    }
}
