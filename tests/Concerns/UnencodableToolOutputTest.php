<?php

declare(strict_types=1);

namespace Tests\Concerns;

use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Artifact;
use Prism\Prism\ValueObjects\ToolOutput;
use RuntimeException;

/*
|--------------------------------------------------------------------------
| Tool output JSON cannot send is a failed call, not a failed run
|--------------------------------------------------------------------------
|
| A tool that returns invalid UTF-8 (in its result, in a ToolError, or in an
| artifact's metadata) fails like any other tool failure: the model is told
| the result could not be recorded, and the run goes on. Sequential and
| concurrent tools alike; nothing throws from encoding the next request.
|
*/

const UNENCODABLE_TEXT = "The tool's result could not be serialised, so it was not recorded.";

beforeEach(function (): void {
    config()->set('prism.providers.anthropic.api_key', 'k');
    config()->set('concurrency.default', 'sync');
    Http::preventStrayRequests();
});

function unencodableReplies(): void
{
    $sequence = Http::sequence()
        ->push([
            'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
            'content' => [['type' => 'tool_use', 'id' => 't1', 'name' => 'bad', 'input' => ['q' => 'a']]],
            'stop_reason' => 'tool_use', 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
        ])
        ->push([
            'id' => 'msg_2', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
            'content' => [['type' => 'text', 'text' => 'ok']],
            'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
        ]);
    Http::fake(['api.anthropic.com/*' => $sequence]);
}

/** @return array<string, mixed> the tool_result blocks of the second request, by id */
function unencodableSentResults(): array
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

it('fails the call, tells the model, and goes on when a tool returns output JSON cannot send', function (bool $concurrent, string $returns): void {
    unencodableReplies();
    $tool = (new Tool)->as('bad')->for('Bad')->withStringParameter('q', 'Query')->using(match ($returns) {
        'string' => fn (string $q): string => "\xff",
        'tool output' => fn (string $q): ToolOutput => new ToolOutput("ok \xB1"),
        // A tool that throws fails with the exception's message in its ToolError.
        'tool error' => fn (string $q): string => throw new RuntimeException("no \xC3"),
        'artifact metadata' => fn (string $q): ToolOutput => new ToolOutput('ok', [new Artifact(base64_encode('x'), 'text/plain', ['name' => "n\xff"])]),
    });
    $tool = $concurrent ? $tool->concurrent() : $tool;

    $response = Prism::text()->using('anthropic', 'claude-sonnet-5-5')->withPrompt('go')
        ->withTools([$tool])->withMaxSteps(3)->asText();

    expect(unencodableSentResults())->toBe(['t1' => UNENCODABLE_TEXT])
        ->and($response->text)->toBe('ok')
        ->and($response->steps[0]->toolResults)->toHaveCount(1)
        ->and($response->steps[0]->toolResults[0]->result)->toBe(UNENCODABLE_TEXT);
})->with([
    'sequential' => false,
    'concurrent' => true,
])->with(['string', 'tool output', 'tool error', 'artifact metadata']);
