<?php

declare(strict_types=1);

namespace Tests\Fixtures\Concurrency;

use Prism\Prism\Tool;

/** A tool class that is its own handler. */
class ForecastTool extends Tool
{
    public function __construct(private readonly CityService $service)
    {
        parent::__construct();

        $this->using($this);
    }

    public function __invoke(string $city = '', string $query = ''): string
    {
        return $this->service->forecast($city);
    }
}
