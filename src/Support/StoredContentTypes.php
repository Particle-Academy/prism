<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Prism\Prism\Exceptions\PrismException;

/**
 * The `type` of a stored block or item replayed to a provider decides which
 * checks apply to it: a `*_tool_result` block has the tool output it holds
 * stripped of cache marks, and pairing reads ids by type. A decoder that binds
 * `type` to an enum without regard to case or separators reads
 * `Web_Search_Tool_Result`, `web-search_tool_result` and `tooluse` as the
 * structural type the checks here compare exactly, so a type only one reading
 * can give is required. The same rule, and the same text, as prism-ts.
 */
class StoredContentTypes
{
    public const MESSAGE = 'Stored provider content in this request could be read as something other than what was checked (a key differing from another only in case or form, a type that is not one plain lower-case name, or a block or item that does not belong where it is), so it was not sent.';

    /**
     * The block and item types that carry a tool call or result id, or that
     * hold or answer a call: Anthropic's tool, server tool and MCP tool blocks
     * and every server tool's `*_tool_result`; OpenAI Responses' function
     * call and its output.
     */
    public const STRUCTURAL = [
        'tool_use',
        'tool_result',
        'server_tool_use',
        'mcp_tool_use',
        'mcp_tool_result',
        'web_search_tool_result',
        'web_fetch_tool_result',
        'code_execution_tool_result',
        'bash_code_execution_tool_result',
        'text_editor_code_execution_tool_result',
        'function_call',
        'function_call_output',
    ];

    /**
     * Whether $type is a string of lower-case ASCII letters, digits and
     * underscores starting with a letter, and not a variant of a structural
     * type: one that becomes a structural type once `_` and `-` are dropped,
     * or that ends like `tool_use` or `tool_result` without their underscores
     * without being a `*_tool_use` or `*_tool_result`.
     */
    public static function isUnambiguous(mixed $type): bool
    {
        if (! is_string($type) || ! self::isPlainName($type)) {
            return false;
        }

        if (in_array($type, self::STRUCTURAL, true)) {
            return true;
        }

        $stripped = self::bare($type);

        if (in_array($stripped, array_map(self::bare(...), self::STRUCTURAL), true)) {
            return false;
        }

        if (str_ends_with($stripped, 'tooluse') && ! str_ends_with($type, '_tool_use')) {
            return false;
        }

        return ! (str_ends_with($stripped, 'toolresult') && ! str_ends_with($type, '_tool_result'));
    }

    /**
     * @throws PrismException with code unreplayable_stored_content
     */
    public static function assertUnambiguous(mixed $type): void
    {
        if (! self::isUnambiguous($type)) {
            throw PrismException::coded('unreplayable_stored_content', self::MESSAGE);
        }
    }

    /** `[a-z][a-z0-9_]*`, read byte by byte: a regex `$` would also accept a trailing newline. */
    protected static function isPlainName(string $type): bool
    {
        $length = strlen($type);

        if ($length === 0) {
            return false;
        }

        for ($i = 0; $i < $length; $i++) {
            $byte = $type[$i];
            $letter = $byte >= 'a' && $byte <= 'z';

            if ($i === 0 ? ! $letter : ! ($letter || ($byte >= '0' && $byte <= '9') || $byte === '_')) {
                return false;
            }
        }

        return true;
    }

    /**
     * A type as a decoder binding it to an enum without regard to case or
     * separators may read it. prism-ts also drops `-`; a type that reaches
     * this has passed isPlainName(), which refuses `-`, so the two agree.
     */
    protected static function bare(string $type): string
    {
        return str_replace('_', '', $type);
    }
}
