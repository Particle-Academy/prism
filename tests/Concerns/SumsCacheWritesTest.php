<?php

declare(strict_types=1);

namespace Tests\Concerns;

use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Streaming\StreamState;
use Prism\Prism\Structured\ResponseBuilder as StructuredResponseBuilder;
use Prism\Prism\Structured\Step as StructuredStep;
use Prism\Prism\Text\ResponseBuilder;
use Prism\Prism\Text\Step;
use Prism\Prism\ValueObjects\Meta;
use Prism\Prism\ValueObjects\Usage;

it('adds up the cache writes of each lifetime', function (string $mode, array $steps, array $expected): void {
    $usages = array_map(fn (array $step): Usage => new Usage(
        promptTokens: 10,
        completionTokens: 5,
        cacheWriteInputTokens: $step[0],
        cacheWrite5mInputTokens: $step[1],
        cacheWrite1hInputTokens: $step[2],
    ), $steps);

    if ($mode === 'stream') {
        $state = new StreamState;
        array_map($state->addUsage(...), $usages);
        $total = $state->usage();
    } else {
        $builder = $mode === 'text' ? new ResponseBuilder : new StructuredResponseBuilder;

        foreach ($usages as $usage) {
            $builder->addStep($mode === 'text'
                ? new Step('{}', FinishReason::Stop, [], [], [], $usage, new Meta('', ''), [], [])
                : new StructuredStep('{}', FinishReason::Stop, $usage, new Meta('', ''), [], []));
        }

        $total = $builder->toResponse()->usage;
    }

    expect([$total->cacheWriteInputTokens, $total->cacheWrite5mInputTokens, $total->cacheWrite1hInputTokens])->toBe($expected);
})->with(['text', 'structured', 'stream'])->with([
    'every step reports them' => [[[248, 148, 100], [200, 120, 80]], [448, 268, 180]],
    'a step does not report its writes' => [[[248, 148, 100], [100, null, null], [10, 10, 0]], [358, null, null]],
    'a step without writes' => [[[248, 148, 100], [0, null, null]], [248, 148, 100]],
    'a step without cache numbers' => [[[null, null, null], [248, 148, 100]], [248, 148, 100]],
    'reported zeros' => [[[0, 0, 0], [0, 0, 0]], [0, 0, 0]],
    'no step reports them' => [[[0, null, null], [0, null, null]], [0, null, null]],
]);

it('keeps the order of the earlier constructor arguments and array keys', function (): void {
    $usage = new Usage(1, 2, 3, 4, 5);

    expect($usage->thoughtTokens)->toBe(5)
        ->and(array_slice($usage->toArray(), 0, 5))->toBe([
            'prompt_tokens' => 1,
            'completion_tokens' => 2,
            'cache_write_input_tokens' => 3,
            'cache_read_input_tokens' => 4,
            'thought_tokens' => 5,
        ]);
});
