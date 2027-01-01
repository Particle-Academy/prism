<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Facades\Tool;
use Prism\Prism\Schema\ObjectSchema;
use Prism\Prism\Schema\StringSchema;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;

/*
 * The calls of a response and their results are lists, so the first one is at
 * 0, whatever else the reply holds.
 */

it('counts the calls of a reply from 0', function (string $way, array $before, int $maxSteps, bool $approval): void {
    config()->set('prism.providers.openai.api_key', 'k');
    $message = fn (string $text): array => ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'status' => 'completed', 'content' => [['type' => 'output_text', 'text' => $text, 'annotations' => []]]];
    $call = fn (int $number): array => ['id' => "fc_{$number}", 'type' => 'function_call', 'call_id' => "call_{$number}", 'name' => 'look', 'arguments' => '{"q":"a"}', 'status' => 'completed'];
    $reply = fn (array $output): array => ['id' => 'r', 'model' => 'm', 'status' => 'completed', 'output' => $output, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]];
    $before = array_map(fn (string $type): array => $type === 'message' ? $message('One moment.') : ['id' => 'rs_1', 'type' => 'reasoning', 'summary' => []], $before);
    Http::swap(new Factory);
    Http::fakeSequence()->push($reply([...$before, $call(1), $call(2)]))->push($reply([$message('{"a":"done"}')]));
    $tool = Tool::as('look')->for('t')->withStringParameter('q', 'q')->using(fn (string $q): string => 'ok');
    $pending = ($way === 'text' ? Prism::text() : Prism::structured()->withSchema(new ObjectSchema('o', 'o', [new StringSchema('a', 'a')], ['a'])))
        ->using('openai', 'gpt-5.2')->withPrompt('go')->withTools([$approval ? $tool->requiresApproval() : $tool])->withMaxSteps($maxSteps);
    $response = $way === 'text' ? $pending->asText() : $pending->asStructured();
    $step = $response->steps[0];
    $messages = $way === 'text' ? $response->messages->all() : $response->steps->last()->messages;

    foreach ([$step->toolCalls, ...($maxSteps === 1 || $approval ? [$response->toolCalls] : []), ...array_map(fn (AssistantMessage $message): array => $message->toolCalls, array_values(array_filter($messages, fn (object $message): bool => $message instanceof AssistantMessage && $message->toolCalls !== [])))] as $calls) {
        expect(array_keys($calls))->toBe([0, 1]);
    }

    foreach ([$step->toolResults, ...array_map(fn (ToolResultMessage $message): array => $message->toolResults, array_values(array_filter($messages, fn (object $message): bool => $message instanceof ToolResultMessage)))] as $results) {
        expect(array_is_list($results))->toBeTrue()->and($results)->toHaveCount($approval ? 0 : 2);
    }
})->with(['text', 'structured'])->with([
    'nothing before' => [[]],
    'text before' => [['message']],
    'reasoning and text before' => [['reasoning', 'message']],
])->with(['the last step' => [1, false], 'a step between' => [3, false], 'needs approval' => [3, true]]);
