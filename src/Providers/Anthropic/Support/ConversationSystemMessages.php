<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\Anthropic\Support;

use Prism\Prism\Providers\Provider;

/**
 * Which Anthropic models accept a `role: "system"` entry inside `messages`.
 *
 * A model outside this list answers such a request with a 400, so the list
 * fails closed: an id it does not know is treated as unsupported, and a
 * caller asks {@see Provider::acceptsSystemMessagesInConversation()}
 * before placing context there. A date-suffixed snapshot id
 * (`claude-opus-5-5-20270101`) is read as its base id.
 *
 * Claude Sonnet 5 is deliberately absent: the provider's sources disagree on
 * it, and a wrong "yes" is a failed request where a wrong "no" only costs the
 * caller a cache position.
 */
class ConversationSystemMessages
{
    public const CLEAR_AT_BETA = 'mid-conversation-system-clear-at-2026-08-21';

    /** @var list<string> */
    public const MODELS = [
        'claude-opus-5',
        'claude-opus-5-5',
        'claude-fable-5',
        'claude-fable-5-1',
        'claude-fable-5-2',
        'claude-mythos-5',
        'claude-mythos-5-1',
        'claude-mythos-5-2',
        'claude-sonnet-5-5',
        'claude-haiku-5-5',
    ];

    public static function supports(string $model): bool
    {
        $base = (string) preg_replace('/-\d{8}\z/', '', trim($model));

        return in_array($base, self::MODELS, true);
    }
}
