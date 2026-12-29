<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\Exceptions;
use InvalidArgumentException;
use LogicException;
use Mockery;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Prism;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\ToolError;
use RuntimeException;
use Tests\Fixtures\AppToolError\ToldFailure;
use Throwable;
use TypeError;

const TOOL_CRASHED = 'Tool execution error: the tool failed and gave no result. It may already have done part of its work. Trying again with the same input may not help.';

class CountHandler
{
    public function __invoke(int $count): string
    {
        return (string) $count;
    }

    public function count(int $count): string
    {
        return (string) $count;
    }

    public static function counted(int $count): string
    {
        return (string) $count;
    }
}

class CountTool extends Tool
{
    public function __construct()
    {
        $this->as('count')->for('Counts')->withNumberParameter('count', 'How many');
    }

    public function __invoke(int $count): string
    {
        return $count > 0 ? (string) $count : $this($count, ...['other' => 1]);
    }
}

function countTool(callable $handler): Tool
{
    return (new Tool)->as('count')->for('Counts')->withNumberParameter('count', 'How many')->using($handler);
}

function countHandler(string $kind): callable
{
    return match ($kind) {
        'closure' => fn (int $count): string => (string) $count,
        'static closure' => static fn (int $count): string => (string) $count,
        'invokable class' => new CountHandler,
        'anonymous class' => new class
        {
            public function __invoke(int $count): string
            {
                return (string) $count;
            }
        },
        'method' => [new CountHandler, 'count'],
        'static method' => CountHandler::class.'::counted',
        'first-class callable of a method' => (new CountHandler)->count(...),
        'first-class callable of a static method' => CountHandler::counted(...),
        'first-class callable of an invokable class' => (new CountHandler)->__invoke(...),
    };
}

beforeEach(function (): void {
    Prism::handleToolErrorsUsing(null);
});

afterEach(function (): void {
    Prism::handleToolErrorsUsing(null);
});

it('tells the model which argument does not fit and reports nothing', function (string $kind, array $args, string $says): void {
    Exceptions::fake();
    $tool = $kind === 'tool class' ? new CountTool : countTool(countHandler($kind));

    $result = $tool->handle(...$args);

    expect($result)->toBeInstanceOf(ToolError::class)
        ->and($result->message)->toStartWith("Parameter validation error: {$says}.");
    Exceptions::assertNothingReported();
})->with([
    'closure', 'static closure', 'invokable class', 'anonymous class', 'method', 'static method',
    'first-class callable of a method', 'first-class callable of a static method',
    'first-class callable of an invokable class', 'tool class',
])->with([
    'wrong type by name' => [['count' => 'many'], 'Type mismatch'],
    'list by name' => [['count' => [1]], 'Type mismatch'],
    'wrong type by place' => [['many'], 'Type mismatch'],
    'nothing given' => [[], 'Missing required parameters'],
    'unknown name' => [['count' => 1, 'other' => 2], 'Unknown parameters'],
]);

it('tells the model about an argument of a PHP function', function (array $args, string $says): void {
    Exceptions::fake();

    $result = countTool('strrev')->handle(...$args);

    expect($result)->toBeInstanceOf(ToolError::class)
        ->and($result->message)->toStartWith("Parameter validation error: {$says}.");
    Exceptions::assertNothingReported();
})->with([
    'wrong type' => [[[1]], 'Type mismatch'],
    'nothing given' => [[], 'Missing required parameters'],
]);

it('tells the model that a named argument is missing', function (bool $anonymousClass): void {
    Exceptions::fake();
    $handler = $anonymousClass ? new class
    {
        public function __invoke(int $first, int $second): string
        {
            return "{$first} {$second}";
        }
    } : fn (int $first, int $second): string => "{$first} {$second}";

    expect((new Tool)->as('two')->for('Takes two')->using($handler)->handle(second: 1)->message)
        ->toStartWith('Parameter validation error: Missing required parameters.');
    Exceptions::assertNothingReported();
})->with([false, true]);

it('gives the fixed text for a failure inside the tool and reports it once', function (callable $handler, string $class): void {
    Exceptions::fake();

    $result = countTool($handler)->handle(count: 1);

    expect($result)->toBeInstanceOf(ToolError::class)->and($result->message)->toBe(TOOL_CRASHED);
    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (Throwable $error): bool => $error::class === $class);
})->with([
    'an exception' => [fn (int $count): string => throw new RuntimeException('private'), RuntimeException::class],
    'an exception about an argument' => [fn (int $count): string => throw new InvalidArgumentException('private'), InvalidArgumentException::class],
    'an exception of Prism' => [fn (int $count): string => throw new PrismException('private'), PrismException::class],
    'a type error the tool throws' => [fn (int $count): string => throw new TypeError('private must be of type int'), TypeError::class],
    'an argument of a PHP function' => [fn (int $count): string => strrev([]), TypeError::class],
    'an argument of a function of the app' => [fn (int $count): string => (new CountHandler)->count('private'), TypeError::class],
    'a missing argument of a function of the app' => [fn (int $count): string => (new CountHandler)->count(), \ArgumentCountError::class],
    'an unknown name in a call of the app' => [fn (int $count): string => (new CountHandler)->count(...['count' => 1, 'private' => 2]), \Error::class],
    'an argument of another tool\'s handler' => [fn (int $count): string => call_user_func(new CountHandler, 'private'), TypeError::class],
    'a declared return type' => [fn (int $count): string => [], TypeError::class],
    'a result that is no text' => [fn (int $count): array => ['private'], PrismException::class],
]);

it('takes a wrong call of itself for a failure of the tool', function (): void {
    Exceptions::fake();

    expect((new CountTool)->handle(count: 0)->message)->toBe(TOOL_CRASHED);
    Exceptions::assertReportedCount(1);
});

it('gives the fixed text for a tool without a handler and reports it', function (): void {
    Exceptions::fake();

    expect((new Tool)->as('empty')->for('Has no handler')->handle()->message)->toBe(TOOL_CRASHED);
    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(PrismException::class);
});

it('reports a failure of a tool inside a tool only there', function (): void {
    Exceptions::fake();
    $inner = countTool(fn (int $count): string => throw new RuntimeException('private'));
    $outer = countTool(fn (int $count): string => $inner->handle(count: $count)->message);

    expect($outer->handle(count: 1))->toBe(TOOL_CRASHED);
    Exceptions::assertReportedCount(1);
});

it('reports nothing when the tool or the app has its own text', function (): void {
    Exceptions::fake();
    $crash = fn (int $count): string => throw new RuntimeException('private');

    expect(countTool($crash)->failed(fn (): string => 'Text of the tool.')->handle(count: 1)->message)->toBe('Text of the tool.');
    Prism::handleToolErrorsUsing(fn (): string => 'Text of the app.');
    expect(countTool($crash)->handle(count: 1)->message)->toBe('Text of the app.');
    Exceptions::assertNothingReported();
});

it('reports both failures when the handler of the app fails as well', function (): void {
    Exceptions::fake();
    Prism::handleToolErrorsUsing(fn () => throw new LogicException('of the handler'));

    expect(countTool(fn (int $count): string => throw new RuntimeException('of the tool'))->handle(count: 1)->message)->toBe('The tool failed.');
    Exceptions::assertReportedCount(2);
    Exceptions::assertReported(fn (LogicException $error): bool => $error->getMessage() === 'of the handler');
    Exceptions::assertReported(fn (RuntimeException $error): bool => $error->getMessage() === 'of the tool');
});

it('gives the text even when reporting fails', function (bool $appFails, string $text): void {
    $handler = Mockery::mock(ExceptionHandler::class);
    $handler->shouldReceive('report')->times($appFails ? 2 : 1)->andThrow(new RuntimeException('log is gone'));
    app()->instance(ExceptionHandler::class, $handler);
    Prism::handleToolErrorsUsing($appFails ? fn () => throw new LogicException('of the handler') : null);

    expect(countTool(fn (int $count): string => throw new RuntimeException('private'))->handle(count: 1)->message)->toBe($text);
})->with([
    'no handler of the app' => [false, TOOL_CRASHED],
    'a failing handler of the app' => [true, 'The tool failed.'],
]);

it('gives the model the message of an exception that is written for it', function (): void {
    Exceptions::fake();
    $tool = countTool(fn (int $count): string => throw new ToldFailure('This order is closed', 0, new RuntimeException('private')));

    expect($tool->handle(count: 1)->message)
        ->toBe('Tool execution error: This order is closed. This error occurred during tool execution, not due to invalid parameters.');
    Exceptions::assertNothingReported();

    Prism::handleToolErrorsUsing(fn (): string => 'Text of the app.');
    expect($tool->handle(count: 1)->message)->toBe('Text of the app.')
        ->and($tool->failed(fn (): string => 'Text of the tool.')->handle(count: 1)->message)->toBe('Text of the tool.');
});

it('ends the message of the exception with one mark', function (string $message, string $sentence): void {
    Exceptions::fake();

    expect(countTool(fn (int $count): string => throw new ToldFailure($message))->handle(count: 1)->message)
        ->toBe("Tool execution error: {$sentence} This error occurred during tool execution, not due to invalid parameters.");
    Exceptions::assertNothingReported();
})->with([
    'no mark' => ['This order is closed', 'This order is closed.'],
    'full stop' => ['This order is closed.', 'This order is closed.'],
    'full stop and white space' => ["This order is closed. \n", 'This order is closed.'],
    'question mark' => ['Which order is meant?', 'Which order is meant?'],
    'exclamation mark' => ['Ask first!', 'Ask first!'],
]);

it('takes an exception for the model without a message for a failure', function (string $message): void {
    Exceptions::fake();

    expect(countTool(fn (int $count): string => throw new ToldFailure($message))->handle(count: 1)->message)->toBe(TOOL_CRASHED);
    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(ToldFailure::class);
})->with(['empty' => [''], 'white space' => [" \n"]]);

it('does not read a previous exception that is written for the model', function (): void {
    Exceptions::fake();

    expect(countTool(fn (int $count): string => throw new RuntimeException('private', 0, new ToldFailure('This order is closed')))->handle(count: 1)->message)
        ->toBe(TOOL_CRASHED);
    Exceptions::assertReportedCount(1);
});
