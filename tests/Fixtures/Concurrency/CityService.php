<?php

declare(strict_types=1);

namespace Tests\Fixtures\Concurrency;

use Closure;
use Prism\Prism\Enums\Provider;

/** A service of an app that makes its own tools. */
class CityService
{
    /** @param  array<string, mixed>  $settings */
    public function __construct(private readonly array $settings = ['provider' => Provider::OpenAI], private readonly ?Keeper $keeper = null) {}

    public function handler(): Closure
    {
        return $this->forecast(...);
    }

    public function forecast(string $city = '', string $query = ''): string
    {
        return $this->settings['provider'] === Provider::OpenAI ? HandlerCases::ran('called') : HandlerCases::ran('other');
    }

    /** Calls a method of its object without naming the object. */
    public function selfHandler(): Closure
    {
        return fn (string $city = '', string $query = ''): string => self::forecast($city);
    }

    public function keptHandler(): Closure
    {
        return fn (string $city = '', string $query = ''): string => HandlerCases::open($this->keeper?->kept)($city);
    }
}
