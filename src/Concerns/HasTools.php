<?php

declare(strict_types=1);

namespace Prism\Prism\Concerns;

use Prism\Prism\Support\TraceArguments;
use Prism\Prism\Tool;
use Prism\Prism\Tools\LaravelMcpTool;
use Throwable;

trait HasTools
{
    /** @var array<int, Tool> */
    protected array $tools = [];

    protected bool $toolErrorHandlingEnabled = true;

    /**
     * @param  array<int, Tool>  $tools
     *
     * @throws \InvalidArgumentException for a tool with no name
     */
    public function withTools(array $tools): self
    {
        try {
            foreach ($tools as $tool) {
                Tool::assertNamed($tool->name());
            }

            $this->tools = array_values(array_filter(
                $tools,
                fn (Tool $tool): bool => ! $tool instanceof LaravelMcpTool || $tool->eligibleForRegistration()
            ));

            return $this;
        } catch (Throwable $error) {
            throw TraceArguments::remove($error);
        }
    }

    /**
     * The tools this request will offer the model.
     *
     * @return array<int, Tool>
     */
    public function tools(): array
    {
        return $this->tools;
    }

    public function withoutToolErrorHandling(): self
    {
        $this->toolErrorHandlingEnabled = false;

        return $this;
    }
}
