<?php

declare(strict_types=1);

namespace Prism\Prism\ValueObjects;

use Prism\Prism\Tool;

/**
 * One tool call about to be dispatched, as a beforeToolDispatch hook sees it.
 *
 * Built in the process that owns the request, after the arguments are parsed
 * and the tool is resolved: `arguments` is exactly what the tool would
 * receive, and `tool` is the instance core would call.
 */
readonly class ToolDispatch
{
    /**
     * @param  array<string, mixed>  $arguments
     */
    public function __construct(
        public string $toolCallId,
        public string $toolName,
        public array $arguments,
        public Tool $tool,
        /** It is about to run in a child process, via Laravel's Concurrency. */
        public bool $concurrent,
        /** Set when an approved call is run on resume: the approval it answers. */
        public ?string $approvalId,
    ) {}
}
