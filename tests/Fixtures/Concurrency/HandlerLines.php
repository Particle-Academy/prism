<?php

declare(strict_types=1);

namespace Tests\Fixtures\Concurrency;

use Closure;
use Prism\Prism\Tool;

/** Two tools whose handlers stand in the source in different ways. The model calls the first of names(). */
class HandlerLines
{
    /** The handler of the called tool cannot be identified by line, so it runs in the process of the request. */
    public const HERE = [
        'two handlers on one line',
        'the other tool is sequential',
        'the other tool has a condition',
        'next handler on the last line',
        'captured closure',
        'closure in the object of the handler',
        'made on one line',
    ];

    /** Every handler has its own lines, or comes from one place. */
    public const THERE = ['own lines', 'made in a loop'];

    public function __construct(private readonly ?Closure $held = null) {}

    /** @return array{0: string, 1: string} the tool that is called, and the one that needs approval */
    public static function names(string $mode): array
    {
        return $mode === 'structured' ? ['search_games', 'get_weather'] : ['weather', 'search'];
    }

    /** @return Tool[] */
    public static function tools(string $mode, string $case): array
    {
        [$called, $other] = self::names($mode);
        $guarded = self::tool($other)->requiresApproval();

        switch ($case) {
            case 'two handlers on one line':
                return [$guarded->using(fn (string $city = ''): string => HandlerLines::ran('other')), self::tool($called)->using(fn (string $city = ''): string => HandlerLines::ran('called'))];

            case 'the other tool is sequential':
                return [$guarded->concurrent(false)->using(fn (string $city = ''): string => HandlerLines::ran('other')), self::tool($called)->using(fn (string $city = ''): string => HandlerLines::ran('called'))];

            case 'the other tool has a condition':
                $guarded->requiresApproval(fn (array $arguments): bool => true);

                return [$guarded->using(fn (string $city = ''): string => HandlerLines::ran('other')), self::tool($called)->using(fn (string $city = ''): string => HandlerLines::ran('called'))];

            case 'next handler on the last line':
                return [self::tool($called)->using(function (string $city = ''): string {
                    static $times = 0;

                    return HandlerLines::ran('called');
                }), $guarded->using(fn (string $city = ''): string => HandlerLines::ran('other'))];

            case 'captured closure':
                [$first, $second] = [fn (string $city): string => HandlerLines::ran('other'), fn (string $city): string => HandlerLines::ran('called')];

                return [
                    $guarded->using($first),
                    self::tool($called)->using(fn (string $city = ''): string => $second($city)),
                ];

            case 'closure in the object of the handler':
                [$first, $second] = [fn (string $city): string => HandlerLines::ran('other'), fn (string $city): string => HandlerLines::ran('called')];

                return [$guarded->using($first), self::tool($called)->using((new self($second))->handler())];

            case 'made on one line':
                return [$guarded, ...array_map(fn (string $name): Tool => HandlerLines::tool($name)->using(fn (string $city = ''): string => HandlerLines::ran('called')), [$called])];

            case 'own lines':
                $guarded->using(fn (string $city = ''): string => HandlerLines::ran('other'));

                return [
                    $guarded,
                    self::tool($called)->using(fn (string $city = ''): string => HandlerLines::ran('called')),
                ];

            case 'made in a loop':
                $tools = [];
                foreach (['other' => $guarded, 'called' => self::tool($called)] as $name => $tool) {
                    $tools[] = $tool->using(fn (string $city = ''): string => HandlerLines::ran($name));
                }

                return $tools;
        }

        return [];
    }

    public static function tool(string $name): Tool
    {
        return (new Tool)->as($name)->for('A tool of the fixture')->concurrent()->using(static fn (): string => HandlerLines::ran('other'))
            ->withStringParameter('city', 'City', false)->withStringParameter('query', 'Query', false);
    }

    /** Notes which handler ran, and in which process. */
    public static function ran(string $handler): string
    {
        $note = $handler.' '.getmypid();
        file_put_contents((string) getenv('PAYLOAD_TOOLS_RAN'), $note.PHP_EOL, FILE_APPEND | LOCK_EX);

        return $note;
    }

    public function handler(): Closure
    {
        return fn (string $city = ''): string => $this->held instanceof Closure ? ($this->held)($city) : '';
    }
}
