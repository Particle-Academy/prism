<?php

declare(strict_types=1);

use Illuminate\Concurrency\ProcessDriver;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\ToolDispatch;

// One check before every tool dispatch, in real child processes: the hook runs in THIS process, and a hook
// that cannot be serialised (it holds a Generator) never reaches a child.
ini_set('display_errors', 'stderr');
$app = require $argv[1].'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config()->set('concurrency.default', 'process');
config()->set('prism.providers.anthropic.api_key', 'fixture-key');
if (! Concurrency::driver() instanceof ProcessDriver) {
    throw new RuntimeException('Fixture requires real process concurrency.');
}

$toolUse = [
    'id' => 'm1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5', 'stop_reason' => 'tool_use',
    'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
    'content' => [
        ['type' => 'tool_use', 'id' => 't1', 'name' => 'alpha', 'input' => ['q' => 'a']],
        ['type' => 'tool_use', 'id' => 't2', 'name' => 'beta', 'input' => ['q' => 'b']],
    ],
];
$done = ['id' => 'm2', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5', 'stop_reason' => 'end_turn',
    'usage' => ['input_tokens' => 1, 'output_tokens' => 1], 'content' => [['type' => 'text', 'text' => 'ok']]];
$doneJson = [...$done, 'content' => [['type' => 'text', 'text' => '{"value":"ok"}']]];
Http::fake(['api.anthropic.com/*' => Http::sequence()->push($toolUse)->push($done)->push($toolUse)->push($doneJson)]);

$tool = fn (string $name): Tool => (new Tool)->as($name)->for($name)->withStringParameter('q', 'Query')->concurrent()
    ->using(static fn (string $q): string => json_encode(['tool' => $name, 'pid' => getmypid()], JSON_THROW_ON_ERROR));

$unserialisable = (static function (): Generator {
    yield 1;
})();
$seen = [];

Prism::text()->using('anthropic', 'claude-opus-5-5')->withPrompt('go')
    ->withTools([$tool('alpha'), $tool('beta')])->withMaxSteps(3)
    ->beforeToolDispatch(function (ToolDispatch $dispatch) use (&$seen, $unserialisable): ?string {
        $seen[] = ['id' => $dispatch->toolCallId, 'concurrent' => $dispatch->concurrent, 'pid' => getmypid(), 'held' => $unserialisable->current()];

        return $dispatch->toolName === 'beta' ? 'beta refused' : null;
    })
    ->asText();

// Again through a handler that keeps the request (and so the hook) on
// itself: a closure that captured the handler would carry the hook along.
Prism::structured()->using('anthropic', 'claude-opus-5-5')->withPrompt('go')
    ->withSchema(new ObjectSchema('result', 'Result', [new StringSchema('value', 'Value')], ['value']))
    ->withTools([$tool('alpha'), $tool('beta')])->withMaxSteps(3)
    ->beforeToolDispatch(function (ToolDispatch $dispatch) use (&$seen, $unserialisable): ?string {
        $seen[] = ['id' => $dispatch->toolCallId, 'concurrent' => $dispatch->concurrent, 'pid' => getmypid(), 'held' => $unserialisable->current()];

        return $dispatch->toolName === 'beta' ? 'beta refused' : null;
    })
    ->asStructured();

$results = [];
foreach (Http::recorded() as [$request]) {
    foreach ($request->data()['messages'] ?? [] as $message) {
        foreach (is_array($message['content']) ? $message['content'] : [] as $block) {
            if (($block['type'] ?? null) === 'tool_result') {
                $results[$block['tool_use_id']] = $block['content'];
            }
        }
    }
}

echo json_encode(['pid' => getmypid(), 'seen' => $seen, 'results' => $results], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES).PHP_EOL;
