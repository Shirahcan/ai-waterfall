<?php

namespace Shirahcan\AiClient\Tests\Laravel;

use Illuminate\Support\Collection;
use Orchestra\Testbench\TestCase;
use Shirahcan\AiClient\Laravel\Fillable\AnswerSheet;
use Shirahcan\AiClient\Laravel\Fillable\Models\FillableAnswer;
use Shirahcan\AiClient\Laravel\Fillable\Models\FillableRequest;
use Shirahcan\AiClient\Laravel\Fillable\Models\FillableVersion;

/**
 * The server's rules against the case list ai-ui's `rules.ts` runs too (the identical file in both packages): what the
 * screen tells a person and what the server refuses must be the same words.
 */
class FillableRulesTest extends TestCase
{
    /** @return array<string, mixed> */
    private function cases(): array
    {
        return json_decode((string) file_get_contents(__DIR__.'/../fixtures/fillable-rules.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_the_same_answers_are_refused(): void
    {
        foreach ($this->cases()['faults'] as [$type, $value, $wrong]) {
            $this->assertSame($wrong, AnswerSheet::fault(['type' => $type, 'label' => 'It', 'options' => ['A']], $value) !== null, $type.' '.json_encode($value));
        }
    }

    public function test_the_same_things_are_missing_in_the_same_words(): void
    {
        $cases = $this->cases();
        foreach ($cases['missing'] as $case) {
            $answers = new Collection;
            foreach ($case['answers'] as $id => $value) {
                $answer = new FillableAnswer;
                $answer->setRawAttributes(['blank_id' => $id, 'source' => in_array($id, $case['suggested'] ?? [], true) ? 'suggested' : 'person']);
                $answers->push($answer->mergeCasts(['value' => 'json'])->forceFill(['value' => $value]));
            }
            $version = (new FillableVersion)->forceFill(['blanks' => $cases['blanks']]);
            $said = (new AnswerSheet((new FillableRequest)->setRelation('version', $version), $answers))->missing($case['role']);
            $this->assertEquals($case['said'], $said, (string) json_encode($case));
        }
    }
}
