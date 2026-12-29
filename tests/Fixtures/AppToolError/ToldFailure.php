<?php

declare(strict_types=1);

namespace Tests\Fixtures\AppToolError;

use Prism\Prism\Contracts\HasMessageForModel;
use RuntimeException;

class ToldFailure extends RuntimeException implements HasMessageForModel {}
