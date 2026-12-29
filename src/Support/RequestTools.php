<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Prism\Prism\Providers\Azure\Maps\ToolChoiceMap as AzureToolChoiceMap;
use Prism\Prism\Providers\Azure\Maps\ToolMap as AzureToolMap;
use Prism\Prism\Providers\DeepSeek\Maps\ToolChoiceMap as DeepSeekToolChoiceMap;
use Prism\Prism\Providers\DeepSeek\Maps\ToolMap as DeepSeekToolMap;
use Prism\Prism\Providers\Gemini\Maps\SchemaMap as GeminiSchemaMap;
use Prism\Prism\Providers\Gemini\Maps\ToolChoiceMap as GeminiToolChoiceMap;
use Prism\Prism\Providers\Gemini\Maps\ToolMap as GeminiToolMap;
use Prism\Prism\Providers\Groq\Maps\ToolChoiceMap as GroqToolChoiceMap;
use Prism\Prism\Providers\Groq\Maps\ToolMap as GroqToolMap;
use Prism\Prism\Providers\Mistral\Maps\ToolChoiceMap as MistralToolChoiceMap;
use Prism\Prism\Providers\Mistral\Maps\ToolMap as MistralToolMap;
use Prism\Prism\Providers\Ollama\Maps\ToolMap as OllamaToolMap;
use Prism\Prism\Providers\OpenRouter\Maps\ToolChoiceMap as OpenRouterToolChoiceMap;
use Prism\Prism\Providers\OpenRouter\Maps\ToolMap as OpenRouterToolMap;
use Prism\Prism\Providers\Qwen\Maps\ToolChoiceMap as QwenToolChoiceMap;
use Prism\Prism\Providers\Qwen\Maps\ToolMap as QwenToolMap;
use Prism\Prism\Providers\Requesty\Maps\ToolChoiceMap as RequestyToolChoiceMap;
use Prism\Prism\Providers\Requesty\Maps\ToolMap as RequestyToolMap;
use Prism\Prism\Providers\XAI\Maps\ToolChoiceMap as XAIToolChoiceMap;
use Prism\Prism\Providers\XAI\Maps\ToolMap as XAIToolMap;
use Prism\Prism\Providers\Z\Maps\ToolChoiceMap as ZToolChoiceMap;
use Prism\Prism\Providers\Z\Maps\ToolMap as ZToolMap;
use Prism\Prism\Structured\Request as StructuredRequest;
use Prism\Prism\Text\Request as TextRequest;

/**
 * The tools and the tool choice of a request, built with the provider's own
 * maps in the order its handler builds them, so that a map refuses here what
 * it refuses when the request is sent. The maps are pure: nothing is sent,
 * fetched or run.
 *
 * @internal
 */
class RequestTools
{
    /**
     * The providers of ReplayPreflight::MESSAGES_ONLY that send tools and a
     * tool choice with a structured request too. The others leave both out,
     * so neither can keep their structured request from being sent.
     */
    public const SENT_WITH_A_SCHEMA = ['Gemini', 'Mistral', 'OpenRouter', 'Requesty', 'Vertex'];

    /**
     * @return array<int, mixed>
     */
    public static function build(string $provider, TextRequest|StructuredRequest $request): array
    {
        if ($request instanceof StructuredRequest && ! in_array($provider, self::SENT_WITH_A_SCHEMA, true)) {
            return [];
        }

        $tools = $request->tools();
        $choice = $request->toolChoice();

        return match ($provider) {
            'Azure' => [AzureToolMap::map($tools), AzureToolChoiceMap::map($choice)],
            'DeepSeek' => [DeepSeekToolMap::map($tools), DeepSeekToolChoiceMap::map($choice)],
            'Gemini' => [GeminiToolMap::map($tools), GeminiToolChoiceMap::map($choice)],
            'Groq' => [GroqToolMap::map($tools), GroqToolChoiceMap::map($choice)],
            'Mistral' => [MistralToolMap::map($tools), MistralToolChoiceMap::map($choice)],
            // Ollama is sent no tool choice.
            'Ollama' => [OllamaToolMap::map($tools)],
            'OpenRouter' => [OpenRouterToolMap::map($tools), OpenRouterToolChoiceMap::map($choice)],
            'Qwen' => [QwenToolMap::map($tools), QwenToolChoiceMap::map($choice)],
            'Requesty' => [RequestyToolMap::map($tools), RequestyToolChoiceMap::map($choice)],
            // Vertex is the only one that sends the schema through this map.
            'Vertex' => [
                GeminiToolMap::map($tools),
                $request instanceof StructuredRequest ? (new GeminiSchemaMap($request->schema()))->toArray() : null,
                GeminiToolChoiceMap::map($choice),
            ],
            'XAI' => [XAIToolMap::map($tools), XAIToolChoiceMap::map($choice)],
            'Z' => [ZToolMap::map($tools), ZToolChoiceMap::map($choice)],
            default => [],
        };
    }
}
