<?php

declare(strict_types=1);

namespace Tests\Fixtures\Concurrency;

use Closure;
use Prism\Prism\Tool;

/** Defines its handler here, and leaves a part of it to the class it is made of. */
class CityTool extends Tool
{
    public function __construct()
    {
        parent::__construct();

        $this->using(fn (string $city = '', string $query = ''): string => static::answer());
    }

    public static function answer(): string
    {
        return HandlerCases::ran('other');
    }

    /** Is called by its name, or as a closure. */
    public static function handler(string $city = '', string $query = ''): string
    {
        return static::answer();
    }

    public function withSelf(): static
    {
        $this->using(fn (string $city = '', string $query = ''): string => self::handler($city));

        return $this;
    }

    public function method(string $city = '', string $query = ''): string
    {
        return static::answer();
    }

    /** The code asks for the name of its function. */
    public static function called(string $city = '', string $query = ''): string
    {
        return HandlerCases::ran(__FUNCTION__ === 'called' ? 'called' : 'other');
    }

    public static function handlerOfThisClass(): Closure
    {
        return static fn (string $city = '', string $query = ''): string => static::answer();
    }
}
