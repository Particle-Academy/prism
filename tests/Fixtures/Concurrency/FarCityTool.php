<?php

declare(strict_types=1);

namespace Tests\Fixtures\Concurrency;

class FarCityTool extends CityTool
{
    public static function answer(): string
    {
        return HandlerCases::ran('called');
    }
}
