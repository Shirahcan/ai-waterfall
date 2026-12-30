<?php

namespace Shirahcan\AiClient\Laravel\Fillable;

use RuntimeException;
use Shirahcan\AiClient\AiClient;
use Shirahcan\AiClient\Laravel\Fillable\Models\FillableAnswer;
use Shirahcan\AiClient\Laravel\Fillable\Models\FillableParticipant;

/**
 * The document as one person prints it to sign by hand (1.151.0): what the sender wrote, what everybody who has finished
 * wrote and signed, and what this person saved so far. No AI, nothing stored.
 *
 * ⚠ Nothing of somebody who is still at work, and no suggestion nobody confirmed.
 */
final class PaperCopy
{
    public function __construct(private readonly AiClient $client, private readonly FillableFiles $files) {}

    public function toPrint(FillableParticipant $who): string
    {
        $request = $who->request;
        $pdf = $this->files->get($request->version->file_ref) ?? throw new RuntimeException("The stored document for request {$request->getKey()} is missing.");
        $roles = $request->participants()->where('status', FillableParticipant::DONE)->pluck('role_key')->push($who->role_key)->filter()->all();
        $blanks = $request->version->blanksById();
        $seen = $request->answers()->get()->filter(fn (FillableAnswer $a) => ($role = $blanks[$a->blank_id]['role'] ?? null) === null || in_array($role, $roles, true));
        $items = (new AnswerSheet($request, $seen))->items($this->files);

        return $items === [] ? $pdf : $this->client->documents()->fillPlaces($pdf, $items)->pdf;
    }
}
