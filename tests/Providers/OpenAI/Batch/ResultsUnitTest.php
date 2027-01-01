<?php

declare(strict_types=1);

namespace Tests\Providers\OpenAI\Batch;

use Prism\Prism\Batch\BatchJob;
use Prism\Prism\Batch\BatchJobRequestCounts;
use Prism\Prism\Batch\BatchResultItem;
use Prism\Prism\Batch\BatchResultStatus;
use Prism\Prism\Batch\BatchStatus;
use Prism\Prism\Providers\OpenAI\Handlers\Batch\Results;
use Prism\Prism\Providers\OpenAI\Support\OutputItems;

function makeBatchJob(string $id, ?string $outputFileId): BatchJob
{
    return new BatchJob(
        id: $id,
        status: BatchStatus::Completed,
        requestCounts: new BatchJobRequestCounts(
            processing: 0,
            succeeded: 2,
            failed: 0,
            canceled: 0,
            expired: 0,
            total: 2,
        ),
        outputFileId: $outputFileId,
    );
}

it('parses succeeded results', function (): void {
    $jsonl = implode("\n", [
        json_encode([
            'custom_id' => 'my-first-request',
            'response' => [
                'status_code' => 200,
                'body' => [
                    'id' => 'resp_001',
                    'model' => 'gpt-4o-2024-08-06',
                    'output' => [[
                        'type' => 'message',
                        'content' => [['type' => 'output_text', 'text' => 'Hello!']],
                    ]],
                    'usage' => ['input_tokens' => 15, 'output_tokens' => 25],
                ],
            ],
            'error' => null,
        ]),
        json_encode([
            'custom_id' => 'my-second-request',
            'response' => [
                'status_code' => 200,
                'body' => [
                    'id' => 'resp_002',
                    'model' => 'gpt-4o-2024-08-06',
                    'output' => [[
                        'type' => 'message',
                        'content' => [['type' => 'output_text', 'text' => 'Nice to meet you!']],
                    ]],
                    'usage' => ['input_tokens' => 12, 'output_tokens' => 20],
                ],
            ],
            'error' => null,
        ]),
    ]);

    $results = new Results(
        retrieveBatch: fn (string $id): BatchJob => makeBatchJob($id, 'file-output-123'),
        downloadFile: fn (string $id): string => $jsonl,
    );

    $items = $results->handle('batch_abc');

    expect($items)->toHaveCount(2)
        ->and($items[0])->toBeInstanceOf(BatchResultItem::class)
        ->and($items[0]->customId)->toBe('my-first-request')
        ->and($items[0]->status)->toBe(BatchResultStatus::Succeeded)
        ->and($items[0]->text)->toBe('Hello!')
        ->and($items[0]->usage->promptTokens)->toBe(15)
        ->and($items[0]->usage->completionTokens)->toBe(25)
        ->and($items[0]->messageId)->toBe('resp_001')
        ->and($items[0]->model)->toBe('gpt-4o-2024-08-06')
        ->and($items[0]->errorType)->toBeNull()
        ->and($items[1]->customId)->toBe('my-second-request')
        ->and($items[1]->status)->toBe(BatchResultStatus::Succeeded)
        ->and($items[1]->text)->toBe('Nice to meet you!');
});

it('parses mixed results including errored and expired', function (): void {
    $jsonl = implode("\n", [
        json_encode([
            'custom_id' => 'req-success',
            'response' => [
                'status_code' => 200,
                'body' => [
                    'id' => 'resp_001',
                    'model' => 'gpt-4o',
                    'output' => [[
                        'type' => 'message',
                        'content' => [['type' => 'output_text', 'text' => 'Hello!']],
                    ]],
                    'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
                ],
            ],
            'error' => null,
        ]),
        json_encode([
            'custom_id' => 'req-http-error',
            'response' => [
                'status_code' => 400,
                'body' => ['error' => ['message' => 'Invalid model', 'type' => 'invalid_request_error']],
            ],
            'error' => null,
        ]),
        json_encode([
            'custom_id' => 'req-expired',
            'response' => null,
            'error' => ['code' => 'batch_expired', 'message' => 'This batch has expired.'],
        ]),
    ]);

    $results = new Results(
        retrieveBatch: fn (string $id): BatchJob => makeBatchJob($id, 'file-output-456'),
        downloadFile: fn (string $id): string => $jsonl,
    );

    $items = $results->handle('batch_abc');

    expect($items)->toHaveCount(3)
        ->and($items[0]->status)->toBe(BatchResultStatus::Succeeded)
        ->and($items[0]->customId)->toBe('req-success')
        ->and($items[1]->status)->toBe(BatchResultStatus::Errored)
        ->and($items[1]->customId)->toBe('req-http-error')
        ->and($items[1]->errorType)->toBe('http_error')
        ->and($items[2]->status)->toBe(BatchResultStatus::Expired)
        ->and($items[2]->customId)->toBe('req-expired')
        ->and($items[2]->errorMessage)->toBe('This batch has expired.');
});

it('skips blank lines in JSONL body', function (): void {
    $jsonl = "\n\n".json_encode([
        'custom_id' => 'req-1',
        'response' => [
            'status_code' => 200,
            'body' => [
                'id' => 'resp_001',
                'model' => 'gpt-4o',
                'output' => [[
                    'type' => 'message',
                    'content' => [['type' => 'output_text', 'text' => 'Hi']],
                ]],
                'usage' => ['input_tokens' => 5, 'output_tokens' => 3],
            ],
        ],
        'error' => null,
    ])."\n\n";

    $results = new Results(
        retrieveBatch: fn (string $id): BatchJob => makeBatchJob($id, 'file-output-789'),
        downloadFile: fn (string $id): string => $jsonl,
    );

    $items = $results->handle('batch_abc');

    expect($items)->toHaveCount(1)
        ->and($items[0]->customId)->toBe('req-1');
});

it('returns an empty array when no output or error file is available', function (): void {
    $results = new Results(
        retrieveBatch: fn (string $id): BatchJob => makeBatchJob($id, null),
        downloadFile: fn (string $id): string => '',
    );

    expect($results->handle('batch_abc'))->toBeArray()->toBeEmpty();
});

it('forwards the batchId to the retrieve callback', function (): void {
    $capturedId = null;

    $results = new Results(
        retrieveBatch: function (string $id) use (&$capturedId): BatchJob {
            $capturedId = $id;

            return makeBatchJob($id, 'file-xyz');
        },
        downloadFile: fn (string $id): string => '',
    );

    $results->handle('batch_my-specific-id');

    expect($capturedId)->toBe('batch_my-specific-id');
});

it('forwards the outputFileId to the download callback', function (): void {
    $capturedFileId = null;

    $results = new Results(
        retrieveBatch: fn (string $id): BatchJob => makeBatchJob($id, 'file-the-output'),
        downloadFile: function (string $id) use (&$capturedFileId): string {
            $capturedFileId = $id;

            return '';
        },
    );

    $results->handle('batch_abc');

    expect($capturedFileId)->toBe('file-the-output');
});

/** The item read from a reply with status 200 and this body. */
function batchItemOf(mixed $body): BatchResultItem
{
    return (new Results(
        retrieveBatch: fn (string $id): BatchJob => makeBatchJob($id, 'file-1'),
        downloadFile: fn (string $id): string => (string) json_encode(['custom_id' => 'r', 'response' => ['status_code' => 200, 'body' => $body], 'error' => null]),
    ))->handle('batch_abc')[0];
}

it('reports a reply without an answer as errored', function (mixed $body): void {
    $item = batchItemOf($body);

    expect([$item->customId, $item->status, $item->text, $item->errorType, $item->errorMessage])
        ->toBe(['r', BatchResultStatus::Errored, null, 'no_answer', 'The provider sent no answer for this request.']);
})->with([
    'no body' => [null],
    'an empty body' => [[]],
    'a body that is a text' => ['Hello'],
    'an empty output' => [['id' => 'resp_1', 'status' => 'completed', 'output' => []]],
    'no output' => [['id' => 'resp_1', 'status' => 'completed']],
    'only reasoning' => [['id' => 'resp_1', 'status' => 'completed', 'output' => [['type' => 'reasoning', 'id' => 'rs_1', 'summary' => []]]]],
    'only reasoning, no status' => [['id' => 'resp_1', 'output' => [['type' => 'reasoning', 'id' => 'rs_1', 'summary' => []]]]],
    'no choices' => [['id' => 'c', 'choices' => []]],
    'no data' => [['object' => 'list', 'data' => []]],
]);

it('reports a failed response as errored with a fixed text', function (array $error, string $type): void {
    $item = batchItemOf(['id' => 'resp_1', 'model' => 'm', 'status' => 'failed', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => 'Hal']]]], 'usage' => ['input_tokens' => 3, 'output_tokens' => 2], ...$error]);

    expect([$item->status, $item->text, $item->errorType, $item->errorMessage])->toBe([BatchResultStatus::Errored, null, $type, 'The provider could not finish this request.'])
        ->and([$item->messageId, $item->model, $item->usage?->promptTokens, $item->usage?->completionTokens])->toBe(['resp_1', 'm', 3, 2]);
})->with([
    'with a code' => [['error' => ['code' => 'server_error', 'message' => 'Down at host-1']], 'server_error'],
    'without an error' => [['error' => null], 'response_failed'],
]);

it('reports a cancelled response as canceled', function (array $output): void {
    $item = batchItemOf(['id' => 'resp_1', 'status' => 'cancelled', 'output' => $output]);

    expect([$item->status, $item->text, $item->errorType, $item->errorMessage])->toBe([BatchResultStatus::Canceled, null, null, null]);
})->with(['without output' => [[]], 'with a part of the text' => [[['type' => 'message', 'content' => [['type' => 'output_text', 'text' => 'Hal']]]]]]);

it('reports every kind of answer as succeeded', function (array $body, string $text): void {
    $item = batchItemOf($body);

    expect([$item->status, $item->text, $item->errorType])->toBe([BatchResultStatus::Succeeded, $text, null]);
})->with([
    'a text' => [['status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => 'Hello']]]]], 'Hello'],
    'a function call' => [['status' => 'completed', 'output' => [['type' => 'function_call', 'call_id' => 'c', 'name' => 'f', 'arguments' => '{}']]], ''],
    'a refusal' => [['status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'refusal', 'refusal' => 'No.']]]]], ''],
    'a hosted call' => [['status' => 'completed', 'output' => [['type' => 'image_generation_call', 'result' => 'aGk=']]], ''],
    'a chat text' => [['choices' => [['message' => ['content' => 'Hello'], 'finish_reason' => 'stop']]], 'Hello'],
    'a chat function call' => [['choices' => [['message' => ['content' => null, 'tool_calls' => [['id' => 'c', 'type' => 'function', 'function' => ['name' => 'f', 'arguments' => '{}']]]], 'finish_reason' => 'tool_calls']]], ''],
    'a chat refusal' => [['choices' => [['message' => ['content' => null, 'refusal' => 'No.'], 'finish_reason' => 'stop']]], ''],
    'embeddings' => [['object' => 'list', 'data' => [['embedding' => [0.1], 'index' => 0]]], ''],
    'an image' => [['created' => 1, 'data' => [['b64_json' => 'aGk=']]], ''],
    'a moderation' => [['id' => 'modr_1', 'results' => [['flagged' => false]]], ''],
]);

it('keeps a reply that was cut off as succeeded, with its text', function (array $body, string $text): void {
    $item = batchItemOf($body);

    expect([$item->status, $item->text])->toBe([BatchResultStatus::Succeeded, $text]);
})->with([
    'incomplete' => [['status' => 'incomplete', 'incomplete_details' => ['reason' => 'max_output_tokens'], 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => 'Hal']]]]], 'Hal'],
    'incomplete, only reasoning' => [['status' => 'incomplete', 'output' => [['type' => 'reasoning', 'id' => 'rs_1', 'summary' => []]]], ''],
    'incomplete, without output' => [['status' => 'incomplete', 'output' => []], ''],
    'length' => [['choices' => [['message' => ['content' => 'Hal'], 'finish_reason' => 'length']]], 'Hal'],
]);

it('reads the text of the last message of an answer', function (array $output, string $text): void {
    $item = batchItemOf(['id' => 'resp_1', 'model' => 'm', 'status' => 'completed', 'output' => $output, 'usage' => ['input_tokens' => 3, 'output_tokens' => 2]]);

    expect($item->status)->toBe(BatchResultStatus::Succeeded)
        ->and($item->text)->toBe($text)
        ->and($item->text)->toBe(OutputItems::finalMessageText($output));
})->with(function (): array {
    $message = fn (array $texts, ?string $phase = null): array => ['type' => 'message', ...($phase === null ? [] : ['phase' => $phase]), 'content' => array_map(fn (string $text): array => ['type' => 'output_text', 'text' => $text], $texts)];

    return [
        'two parts' => [[$message(['One. ', 'Two.'])], 'One. Two.'],
        'two messages' => [[$message(['One. ']), $message(['Two. ', 'Three.'])], 'Two. Three.'],
        'a comment before the answer' => [[$message(['Looking.'], 'commentary'), $message(['One. ', 'Two.'], 'final_answer')], 'One. Two.'],
        'a comment after the answer' => [[$message(['One.'], 'final_answer'), $message(['Looked.'], 'commentary')], 'One.'],
        'two answers' => [[$message(['One. '], 'final_answer'), ['type' => 'reasoning', 'summary' => []], $message(['Two. ', 'Three.'], 'final_answer')], 'Two. Three.'],
        'a refusal beside a text' => [[['type' => 'message', 'content' => [['type' => 'refusal', 'refusal' => 'No.'], ['type' => 'output_text', 'text' => 'One.']]]], 'One.'],
        'a call alone' => [[['type' => 'function_call', 'call_id' => 'c', 'name' => 'pay', 'arguments' => '{}']], ''],
        'parts that are no objects' => [[['type' => 'message', 'content' => ['x', null, ['type' => 'output_text', 'text' => 'One.']]], null], 'One.'],
        'content that is no list' => [[['type' => 'message', 'content' => null]], ''],
    ];
});
