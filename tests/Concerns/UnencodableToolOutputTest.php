<?php

declare(strict_types=1);

namespace Tests\Concerns;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Http;
use Laravel\Mcp\Request as McpRequest;
use Laravel\Mcp\Response as McpResponse;
use Laravel\Mcp\Server\Tool as McpTool;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Tool;
use Prism\Prism\Tools\LaravelMcpTool;
use Prism\Prism\ValueObjects\Artifact;
use Prism\Prism\ValueObjects\ToolError;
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
    $tool = match ($returns) {
        // A Laravel MCP tool, whose text core reads out of its Response.
        'mcp tool' => new LaravelMcpTool(new class extends McpTool
        {
            protected string $name = 'bad';

            protected string $description = 'Bad';

            public function handle(McpRequest $request): McpResponse
            {
                return McpResponse::text("mcp \xff");
            }

            public function schema(JsonSchema $schema): array
            {
                return ['q' => $schema->string()];
            }
        }),
        // A Tool subclass that answers through __invoke.
        'tool subclass' => new class extends Tool
        {
            public function __construct()
            {
                $this->as('bad')->for('Bad')->withStringParameter('q', 'Query');
            }

            public function __invoke(string $q): string
            {
                return "sub \xff";
            }
        },
        // A Tool subclass with its own state, read and changed by the call.
        'stateful subclass' => new class extends Tool
        {
            public int $calls = 0;

            /** @var list<string> */
            public array $seen = [];

            public function __construct(protected string $prefix = "state \xff")
            {
                $this->as('bad')->for('Bad')->withStringParameter('q', 'Query');
            }

            public function __invoke(string $q): string
            {
                $this->calls++;
                $this->seen[] = $q;

                return $this->prefix.$this->calls;
            }
        },
        // A stateful Tool subclass that overrides handle() itself.
        'stateful handle override' => new class extends Tool
        {
            /** @var array<string, string> */
            protected array $cache = ['a' => "cached \xC3"];

            public function __construct()
            {
                $this->as('bad')->for('Bad')->withStringParameter('q', 'Query');
            }

            public function handle(...$args): string|ToolOutput|ToolError
            {
                return new ToolOutput($this->cache[$args['q'] ?? $args[0] ?? 'a'] ?? "miss \xff");
            }
        },
        default => (new Tool)->as('bad')->for('Bad')->withStringParameter('q', 'Query')->using(match ($returns) {
            'string' => fn (string $q): string => "\xff",
            'tool output' => fn (string $q): ToolOutput => new ToolOutput("ok \xB1"),
            // A tool that throws fails with the exception's message in its ToolError.
            'tool error' => fn (string $q): string => throw new RuntimeException("no \xC3"),
            'artifact metadata' => fn (string $q): ToolOutput => new ToolOutput('ok', [new Artifact(base64_encode('x'), 'text/plain', ['name' => "n\xff"])]),
        }),
    };
    $tool = $concurrent ? $tool->concurrent() : $tool;

    $response = Prism::text()->using('anthropic', 'claude-sonnet-5-5')->withPrompt('go')
        ->withTools([$tool])->withMaxSteps(3)->asText();

    expect(unencodableSentResults())->toBe(['t1' => UNENCODABLE_TEXT])
        ->and($response->text)->toBe('ok')
        ->and($response->steps[0]->toolResults)->toHaveCount(1)
        ->and($response->steps[0]->toolResults[0]->result)->toBe(UNENCODABLE_TEXT);

    if ($returns === 'stateful subclass') {
        // The subclass ran once, with its state intact.
        expect($tool->calls)->toBe(1)->and($tool->seen)->toBe(['a']);
    }
})->with([
    'sequential' => false,
    'concurrent' => true,
])->with(['string', 'tool output', 'tool error', 'artifact metadata', 'mcp tool', 'tool subclass', 'stateful subclass', 'stateful handle override']);
