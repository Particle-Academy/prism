<?php

declare(strict_types=1);

namespace Prism\Prism\Providers\OpenAICompatible\Handlers;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Prism\Prism\Concerns\CallsTools;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Providers\OpenAICompatible\Maps\FinishReasonMap;
use Prism\Prism\Providers\OpenAICompatible\Maps\MessageMap;
use Prism\Prism\Providers\OpenAICompatible\Maps\ToolCallMap;
use Prism\Prism\Providers\OpenAICompatible\Maps\ToolChoiceMap;
use Prism\Prism\Providers\OpenAICompatible\Maps\ToolMap;
use Prism\Prism\Providers\OpenAICompatible\Maps\UsageMap;
use Prism\Prism\Text\Request;
use Prism\Prism\Text\Response as TextResponse;
use Prism\Prism\Text\ResponseBuilder;
use Prism\Prism\Text\Step;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\ToolResultMessage;
use Prism\Prism\ValueObjects\Meta;

class Text
{
    use CallsTools;

    protected ResponseBuilder $responseBuilder;

    public function __construct(
        protected PendingRequest $client,
        protected string $providerName,
    ) {
        $this->responseBuilder = new ResponseBuilder;
    }

    public function handle(Request $request): TextResponse
    {
        $data = $this->sendRequest($request);

        $text = $this->extractText(data_get($data, 'choices.0.message.content'));
        $finishReason = FinishReasonMap::map(data_get($data, 'choices.0.finish_reason'));
        $toolCalls = ToolCallMap::map(data_get($data, 'choices.0.message.tool_calls') ?? []);

        // Some services finish with "stop" although the model called a tool.
        if ($toolCalls !== [] && $finishReason === FinishReason::Stop) {
            $finishReason = FinishReason::ToolCalls;
        }

        $toolResults = $finishReason === FinishReason::ToolCalls
            ? $this->callTools($request->tools(), $toolCalls)
            : [];

        $this->responseBuilder->addStep(new Step(
            text: $text,
            finishReason: $finishReason,
            toolCalls: $toolCalls,
            toolResults: $toolResults,
            providerToolCalls: [],
            usage: UsageMap::map(data_get($data, 'usage') ?? []),
            meta: new Meta(
                id: data_get($data, 'id') ?? '',
                model: data_get($data, 'model') ?? $request->model(),
            ),
            messages: $request->messages(),
            systemPrompts: $request->systemPrompts(),
            additionalContent: [],
            raw: $data,
        ));

        if ($finishReason !== FinishReason::ToolCalls) {
            return $this->responseBuilder->toResponse();
        }

        $request->addMessage(new AssistantMessage($text, $toolCalls));
        $request->addMessage(new ToolResultMessage($toolResults));
        $request->resetToolChoice();

        return $this->responseBuilder->steps->count() < $request->maxSteps()
            ? $this->handle($request)
            : $this->responseBuilder->toResponse();
    }

    /**
     * Most services send a string, some a list of parts.
     */
    protected function extractText(mixed $content): string
    {
        if (! is_array($content)) {
            return (string) $content;
        }

        return implode('', array_map(
            fn (mixed $part): string => data_get($part, 'type') === 'text' ? (string) data_get($part, 'text') : '',
            $content
        ));
    }

    /**
     * @return array<string, mixed>
     */
    protected function sendRequest(Request $request): array
    {
        /** @var Response $response */
        $response = $this->client->post(
            'chat/completions',
            array_merge(
                // Provider options go first so the request settings below always win.
                $request->providerOptions(),
                Arr::whereNotNull([
                    'model' => $request->model(),
                    'messages' => (new MessageMap($request->messages(), $request->systemPrompts()))(),
                    'max_tokens' => $request->maxTokens(),
                    'temperature' => $request->temperature(),
                    'top_p' => $request->topP(),
                    'tools' => ToolMap::map($request->tools()) ?: null,
                    'tool_choice' => ToolChoiceMap::map($request->toolChoice()),
                ])
            )
        );

        $data = $response->json();

        if (! is_array($data) || ! is_array(data_get($data, 'choices.0.message'))) {
            throw PrismException::providerResponseError(sprintf(
                '%s Error: %s',
                $this->providerName,
                data_get($data, 'error.message') ?? 'the response has no message'
            ), $response->status(), $response->body());
        }

        return $data;
    }
}
