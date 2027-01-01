<?php

declare(strict_types=1);

namespace Tests\Comparison;

/**
 * Describes how two records of the same case differ, in sentences that are the
 * same for every case with the same kind of difference.
 */
class Differences
{
    /** @var array<string, array{base: mixed, head: mixed}> */
    protected array $found = [];

    /**
     * The first one comes first in time, so it may be the cause of the others.
     *
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $head
     * @return array<string, array{base: mixed, head: mixed}>
     */
    public static function between(array $base, array $head): array
    {
        if ($base === $head) {
            return [];
        }

        return (new self)->compare($base, $head);
    }

    /**
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $head
     * @return array<string, array{base: mixed, head: mixed}>
     */
    protected function compare(array $base, array $head): array
    {
        // In the order things happen, because the first difference often causes the others.
        $requests = [count($base['requests']), count($head['requests'])];

        if ($requests[0] !== $requests[1]) {
            $this->add(match (true) {
                $requests[1] === 0 => 'requests: none is sent',
                $requests[1] < $requests[0] => 'requests: fewer are sent',
                default => 'requests: more are sent',
            }, ...$requests);
        }

        $this->compareLists('requests', $base['requests'], $head['requests'], false);
        $this->compareTools($base['tools'], $head['tools']);
        $this->compareExceptions('exception', $base['exception'], $head['exception']);
        $this->compareEvents($base['events'], $head['events']);

        // With an exception on one side there is nothing to compare the response with.
        if ($base['response'] !== null && $head['response'] !== null) {
            $this->compareValues('response', $base['response'], $head['response']);
            $this->compareExceptions('next request', $base['next_request']['exception'], $head['next_request']['exception']);
            $this->compareLists('next request', $base['next_request']['requests'], $head['next_request']['requests'], true);
        }

        // Only comparable when the same number of ids was made.
        if (count($base['ids']) === count($head['ids']) && $base['ids'] !== $head['ids']) {
            $this->add('generated ids: other ones are equal to each other', $base['ids'], $head['ids']);
        }

        // Never lose a difference because no sentence fits it.
        if ($this->found === []) {
            $this->add('something else', $base, $head);
        }

        return $this->found;
    }

    protected function add(string $difference, mixed $base, mixed $head): void
    {
        $this->found[$difference] ??= ['base' => $base, 'head' => $head];
    }

    /**
     * @param  array{class: string, message: string}|null  $base
     * @param  array{class: string, message: string}|null  $head
     */
    protected function compareExceptions(string $name, ?array $base, ?array $head): void
    {
        if ($base === $head) {
            return;
        }

        $this->add(match (true) {
            $base === null => "{$name}: {$this->shortClass($head)} is thrown",
            $head === null => "{$name}: {$this->shortClass($base)} is no longer thrown",
            $base['class'] !== $head['class'] => "{$name}: {$this->shortClass($head)} instead of {$this->shortClass($base)}",
            default => "{$name}: {$this->shortClass($head)} has another message",
        }, $base, $head);
    }

    /**
     * @param  array{class: string, message: string}  $exception
     */
    protected function shortClass(array $exception): string
    {
        return basename(str_replace('\\', '/', $exception['class']));
    }

    /**
     * @param  array<int, string>  $base
     * @param  array<int, string>  $head
     */
    protected function compareTools(array $base, array $head): void
    {
        if ($base === $head) {
            return;
        }

        $this->add(match (true) {
            count($head) < count($base) => 'tools: fewer are run',
            count($head) > count($base) => 'tools: more are run',
            default => 'tools: other ones are run, or in another order',
        }, $base, $head);
    }

    /**
     * Step by step, so that a step more or less is one difference.
     *
     * @param  array<int, array<string, mixed>>  $base
     * @param  array<int, array<string, mixed>>  $head
     */
    protected function compareEvents(array $base, array $head): void
    {
        [$baseSteps, $baseEnd] = $this->steps($base);
        [$headSteps, $headEnd] = $this->steps($head);

        if (count($baseSteps) !== count($headSteps)) {
            $this->add(
                count($headSteps) < count($baseSteps) ? 'events: fewer steps' : 'events: more steps',
                $this->types($base),
                $this->types($head)
            );
        } else {
            $this->compareEventLists($baseEnd, $headEnd);
        }

        foreach (array_slice($headSteps, 0, count($baseSteps)) as $number => $step) {
            $this->compareEventLists($baseSteps[$number], $step);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $events
     * @return array{0: array<int, array<int, array<string, mixed>>>, 1: array<int, array<string, mixed>>}
     */
    protected function steps(array $events): array
    {
        $steps = [];
        $current = [];

        foreach ($events as $event) {
            $current[] = $event;

            if ($event['@type'] === 'StepFinishEvent') {
                $steps[] = $current;
                $current = [];
            }
        }

        return [$steps, $current];
    }

    /**
     * @param  array<int, array<string, mixed>>  $base
     * @param  array<int, array<string, mixed>>  $head
     */
    protected function compareEventLists(array $base, array $head): void
    {
        $i = $j = 0;
        $common = $this->commonLengths($base, $head);

        while ($i < count($base) || $j < count($head)) {
            if (isset($base[$i], $head[$j]) && $base[$i]['@type'] === $head[$j]['@type']) {
                $this->compareValues("events: {$base[$i]['@type']}", $base[$i], $head[$j]);
                $i++;
                $j++;
            } elseif (! isset($base[$i]) || (isset($head[$j]) && $common[$i][$j + 1] >= $common[$i + 1][$j])) {
                $next = $base[$i]['@type'] ?? 'the end';
                $this->add("events: {$head[$j]['@type']} is added before {$next}", $this->types($base), $this->types($head));
                $j++;
            } else {
                $next = $head[$j]['@type'] ?? 'the end';
                $this->add("events: {$base[$i]['@type']} is removed before {$next}", $this->types($base), $this->types($head));
                $i++;
            }
        }
    }

    /**
     * The length of the longest common list of types from each position on.
     *
     * @param  array<int, array<string, mixed>>  $base
     * @param  array<int, array<string, mixed>>  $head
     * @return array<int, array<int, int>>
     */
    protected function commonLengths(array $base, array $head): array
    {
        $lengths = array_fill(0, count($base) + 1, array_fill(0, count($head) + 1, 0));

        for ($i = count($base) - 1; $i >= 0; $i--) {
            for ($j = count($head) - 1; $j >= 0; $j--) {
                $lengths[$i][$j] = $base[$i]['@type'] === $head[$j]['@type']
                    ? $lengths[$i + 1][$j + 1] + 1
                    : max($lengths[$i + 1][$j], $lengths[$i][$j + 1]);
            }
        }

        return $lengths;
    }

    /**
     * @param  array<int, array<string, mixed>>  $events
     * @return array<int, string>
     */
    protected function types(array $events): array
    {
        return array_column($events, '@type');
    }

    protected function compareValues(string $path, mixed $base, mixed $head): void
    {
        if ($base === $head) {
            return;
        }

        if (! is_array($base) || ! is_array($head)) {
            $this->add($path.match (true) {
                $this->isEmpty($base) && $this->isEmpty($head) => ' is empty in another way',
                $this->isEmpty($base) => ' is filled in',
                $this->isEmpty($head) => ' is emptied',
                default => ' changes',
            }, $base, $head);

            return;
        }

        if (($base['@type'] ?? null) !== ($head['@type'] ?? null)) {
            $this->add("{$path} is another object", $base, $head);

            return;
        }

        if (array_is_list($base) && array_is_list($head)) {
            $this->compareLists($path, $base, $head, true);

            return;
        }

        foreach (array_keys($base + $head) as $key) {
            $name = is_int($key) ? "{$path}.*" : "{$path}.{$key}";

            if (! array_key_exists($key, $base)) {
                $this->add("{$name} is added", null, $head[$key]);
            } elseif (! array_key_exists($key, $head)) {
                $this->add("{$name} is removed", $base[$key], null);
            } else {
                $this->compareValues($name, $base[$key], $head[$key]);
            }
        }
    }

    /**
     * @param  array<int, mixed>  $base
     * @param  array<int, mixed>  $head
     */
    protected function compareLists(string $path, array $base, array $head, bool $compareLength): void
    {
        if ($compareLength && count($base) !== count($head)) {
            $this->add(count($head) < count($base) ? "{$path} has fewer entries" : "{$path} has more entries", $base, $head);

            // When entries were only added or removed, the others didn't change.
            [$base, $head] = $this->withoutCommonEnds($base, $head);
        }

        foreach (array_slice($head, 0, count($base)) as $index => $item) {
            $this->compareValues("{$path}.*", $base[$index], $item);
        }
    }

    /**
     * @param  array<int, mixed>  $base
     * @param  array<int, mixed>  $head
     * @return array{0: array<int, mixed>, 1: array<int, mixed>}
     */
    protected function withoutCommonEnds(array $base, array $head): array
    {
        while ($base !== [] && $head !== [] && $base[0] === $head[0]) {
            array_shift($base);
            array_shift($head);
        }

        while ($base !== [] && $head !== [] && end($base) === end($head)) {
            array_pop($base);
            array_pop($head);
        }

        return [$base, $head];
    }

    protected function isEmpty(mixed $value): bool
    {
        return in_array($value, [null, '', []], true);
    }
}
