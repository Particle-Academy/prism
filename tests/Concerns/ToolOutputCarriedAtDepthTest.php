<?php

declare(strict_types=1);

namespace Tests\Concerns;

use ArrayObject;
use Illuminate\Support\Facades\Http;
use JsonSerializable;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Artifact;
use Prism\Prism\ValueObjects\ToolOutput;
use RuntimeException;
use stdClass;

/*
|--------------------------------------------------------------------------
| Tool output is checked at every depth before it is recorded
|--------------------------------------------------------------------------
|
| JSON carries null, booleans, integers, finite floats, UTF-8 text, and
| arrays, plain objects and JsonSerializable values made of those. Any other
| value, at any depth, would be written as something other than itself, so
| the call fails like any unsendable output: the model is told its result
| could not be recorded, and sibling calls keep their own results.
|
*/

const CARRIED_UNSENDABLE = "The tool's result could not be serialised, so it was not recorded.";

beforeEach(function (): void {
    config()->set('prism.providers.anthropic.api_key', 'k');
    config()->set('concurrency.default', 'sync');
    Http::preventStrayRequests();
});

function carriedReplies(): void
{
    $sequence = Http::sequence()
        ->push([
            'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
            'content' => [
                ['type' => 'tool_use', 'id' => 't1', 'name' => 'probe', 'input' => ['q' => 'a']],
                ['type' => 'tool_use', 'id' => 't2', 'name' => 'plain', 'input' => ['q' => 'b']],
            ],
            'stop_reason' => 'tool_use', 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
        ])
        ->push([
            'id' => 'msg_2', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
            'content' => [['type' => 'text', 'text' => 'ok']],
            'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
        ]);
    Http::fake(['api.anthropic.com/*' => $sequence]);
}

/** @return array<string, mixed> the tool_result content of the second request, by id */
function carriedSentResults(): array
{
    $calls = Http::recorded()->values();
    expect($calls)->toHaveCount(2);
    $results = [];

    foreach ($calls[1][0]->data()['messages'] as $message) {
        foreach (is_array($message['content']) ? $message['content'] : [] as $block) {
            if (($block['type'] ?? null) === 'tool_result') {
                $results[$block['tool_use_id']] = $block['content'];
            }
        }
    }

    return $results;
}

/** @param array<string, mixed> $metadata */
function carriedRun(array $metadata, bool $concurrent): array
{
    carriedReplies();
    $probe = (new Tool)->as('probe')->for('Probe')->withStringParameter('q', 'Query')
        ->using(fn (string $q): ToolOutput => new ToolOutput('probed', [new Artifact(base64_encode('x'), 'text/plain', $metadata)]));
    $plain = (new Tool)->as('plain')->for('Plain')->withStringParameter('q', 'Query')
        ->using(fn (string $q): string => 'plain ok');

    $tools = $concurrent ? [$probe->concurrent(), $plain->concurrent()] : [$probe, $plain];

    Prism::text()->using('anthropic', 'claude-sonnet-5-5')->withPrompt('go')
        ->withTools($tools)->withMaxSteps(3)->asText();

    return carriedSentResults();
}

function carriedHidden(): object
{
    return new class
    {
        public string $shown = 'a';

        protected string $hidden = 'b';
    };
}

function carriedSerialisable(mixed $output): JsonSerializable
{
    return new class($output) implements JsonSerializable
    {
        public function __construct(protected mixed $output) {}

        public function jsonSerialize(): mixed
        {
            return $this->output instanceof RuntimeException ? throw $this->output : $this->output;
        }
    };
}

it('fails only the call whose output holds an unsendable value at depth', function (callable $value, bool $concurrent): void {
    $sent = carriedRun(['outer' => ['inner' => [$value()]]], $concurrent);

    expect($sent)->toBe(['t1' => CARRIED_UNSENDABLE, 't2' => 'plain ok']);
})->with([
    'a closure' => [fn (): callable => fn (): int => 1],
    'an object with a protected property' => [fn (): object => carriedHidden()],
    'an ArrayObject' => [fn (): object => new ArrayObject(['a' => 1])],
    'a plain object holding a closure' => [function (): stdClass {
        $object = new stdClass;
        $object->fn = fn (): int => 1;

        return $object;
    }],
    'a JsonSerializable whose output holds a closure' => [fn (): JsonSerializable => carriedSerialisable(['fn' => fn (): int => 1])],
    'a JsonSerializable that throws' => [fn (): JsonSerializable => carriedSerialisable(new RuntimeException('no'))],
    'an infinite float' => [fn (): float => INF],
    'text that is not UTF-8' => [fn (): string => "bad \xff"],
    'a key that is not UTF-8' => [fn (): array => ["k\xff" => 1]],
])->with([
    'sequential' => false,
    'concurrent' => true,
]);

it('records output made of carried values at every depth', function (callable $value, bool $concurrent): void {
    $sent = carriedRun(['outer' => ['inner' => [$value()]]], $concurrent);

    expect($sent)->toBe(['t1' => 'probed', 't2' => 'plain ok']);
})->with([
    'scalars' => [fn (): array => [null, true, 1, 1.5, 'text']],
    'a plain object' => [function (): stdClass {
        $object = new stdClass;
        $object->a = ['b' => 1];

        return $object;
    }],
    'a JsonSerializable of carried values' => [fn (): JsonSerializable => carriedSerialisable(['a' => [1, 'two']])],
])->with([
    'sequential' => false,
    'concurrent' => true,
]);

it('fails a call whose output nests deeper than JSON carries', function (): void {
    $deep = 'leaf';

    for ($i = 0; $i < 600; $i++) {
        $deep = [$deep];
    }

    expect(carriedRun(['deep' => $deep], false))->toBe(['t1' => CARRIED_UNSENDABLE, 't2' => 'plain ok']);
});
