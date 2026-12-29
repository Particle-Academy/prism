<?php

declare(strict_types=1);

namespace Tests;

use Closure;
use Illuminate\Support\Facades\Exceptions;
use LogicException;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\ToolError;
use RuntimeException;
use Throwable;
use TypeError;

function searchTool(?Throwable $error = null): Tool
{
    return (new Tool)
        ->as('search')
        ->for('Search the web')
        ->withStringParameter('query', 'What to search for')
        ->using(fn (string $query): string => $error instanceof Throwable ? throw $error : "Results for {$query}");
}

afterEach(function (): void {
    Prism::handleToolErrorsUsing(null);
});

it('uses the default message without a handler, and again after the handler is removed', function (): void {
    $tool = searchTool(new RuntimeException('Timeout'));
    $default = 'Tool execution error: Timeout. This error occurred during tool execution, not due to invalid parameters.';

    expect($tool->handle(query: 'prism')->message)->toBe($default);

    Prism::handleToolErrorsUsing(fn (): string => 'Search is down.');
    expect($tool->handle(query: 'prism')->message)->toBe('Search is down.');

    Prism::handleToolErrorsUsing(null);
    expect($tool->handle(query: 'prism')->message)->toBe($default);
});

it('gives the handler the error, the tool and the parameters', function (array $arguments): void {
    $error = new RuntimeException('Timeout');
    $tool = searchTool($error);
    $received = null;

    Prism::handleToolErrorsUsing(function (Throwable $error, Tool $tool, array $params) use (&$received): string {
        $received = [$error, $tool, $params];

        return 'Search is down.';
    });

    $result = $tool->handle(...$arguments);

    expect($result)->toBeInstanceOf(ToolError::class)
        ->and($result->message)->toBe('Search is down.')
        ->and($received)->toBe([$error, $tool, ['query' => 'prism']]);
})->with([
    'named' => [['query' => 'prism']],
    'positional' => [['prism']],
]);

it('gives the handler invalid parameters too', function (): void {
    Prism::handleToolErrorsUsing(fn (Throwable $error): string => $error instanceof TypeError ? 'Invalid parameters.' : 'Failed.');

    expect(searchTool()->handle(query: ['prism'])->message)->toBe('Invalid parameters.');
});

it('asks the failed handler of the tool first', function (): void {
    $asked = false;

    Prism::handleToolErrorsUsing(function () use (&$asked): string {
        $asked = true;

        return 'From the application.';
    });

    $tool = searchTool(new RuntimeException('Timeout'))->failed(fn (): string => 'From the tool.');

    expect($tool->handle(query: 'prism')->message)->toBe('From the tool.')
        ->and($asked)->toBeFalse();
});

it('leaves tools without error handling alone', function (): void {
    Prism::handleToolErrorsUsing(fn (): string => 'Search is down.');

    expect(fn (): mixed => searchTool(new RuntimeException('Timeout'))->withoutErrorHandling()->handle(query: 'prism'))
        ->toThrow(RuntimeException::class, 'Timeout')
        ->and(fn (): mixed => searchTool()->withoutErrorHandling()->handle(query: ['prism']))
        ->toThrow(PrismException::class);
});

it('reports both errors when the handler throws', function (): void {
    Exceptions::fake();

    $toolError = new RuntimeException('Timeout');
    $handlerError = new LogicException('Broken handler');

    Prism::handleToolErrorsUsing(fn () => throw $handlerError);

    expect(searchTool($toolError)->handle(query: 'prism')->message)->toBe('The tool failed.');

    Exceptions::assertReported(fn (LogicException $error): bool => $error === $handlerError);
    Exceptions::assertReported(fn (RuntimeException $error): bool => $error === $toolError);
    Exceptions::assertReportedCount(2);
});

it('still answers the model when reporting fails', function (): void {
    Exceptions::fake()->throwOnReport();

    Prism::handleToolErrorsUsing(fn () => throw new LogicException('Broken handler'));

    expect(searchTool(new RuntimeException('Timeout'))->handle(query: 'prism')->message)->toBe('The tool failed.');

    Exceptions::assertReportedCount(2);
});

it('tells the model that the tool failed when the handler gives no message', function (callable $handler): void {
    Exceptions::fake();

    Prism::handleToolErrorsUsing($handler(...));

    expect(searchTool(new RuntimeException('Timeout'))->handle(query: 'prism')->message)->toBe('The tool failed.');

    Exceptions::assertNothingReported();
})->with([
    'returns null' => fn (): Closure => fn (): null => null,
    'returns an array' => fn (): Closure => fn (): array => ['message' => 'Failed.'],
]);

it('does not call the handler when the tool succeeds', function (): void {
    Prism::handleToolErrorsUsing(fn (): string => 'Search is down.');

    expect(searchTool()->handle(query: 'prism'))->toBe('Results for prism');
});
