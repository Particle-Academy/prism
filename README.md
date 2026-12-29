<p align="center">
  <img src="assets/prism-logo.webp" />
</p>

<p align="center">
    <a href="https://packagist.org/packages/particle-academy/prism">
        <img src="https://poser.pugx.org/particle-academy/prism/d/total.svg" alt="Total Downloads">
    </a>
    <a href="https://packagist.org/packages/particle-academy/prism">
        <img src="https://poser.pugx.org/particle-academy/prism/v/stable.svg" alt="Latest Stable Version">
    </a>
    <a href="https://packagist.org/packages/particle-academy/prism">
        <img src="https://poser.pugx.org/particle-academy/prism/license.svg" alt="License">
    </a>
</p>

# Prism

Prism is a powerful Laravel package for integrating Large Language Models (LLMs) into your applications. It provides a fluent interface for generating text, handling multi-step conversations, and utilizing tools with various AI providers. This way, you can focus on developing outstanding AI applications for your users without getting lost in the technical intricacies.

> **Working on this package?** Read **[`AGENTS.md`](AGENTS.md)** first — the boundary
> this package has to hold, the gates that must be green, and the traps that have
> already caught someone.
> `@link AGENTS.md`

## Official Documentation

Official documentation can be found on the [Prism website](https://ai.particle.academy/docs).

## Known limits

- On Anthropic, a stored content block of a type Prism does not know is sent as it is stored.
- On the OpenAI Responses API, only messages, reasoning and function calls of a reply are sent back. Other items are left out, without an error.
- The provider may still bill a reply that Prism refuses.
- When the only approval request for a call names it by its second id (`resultId`, the `call_id` on OpenAI Responses), the reason of a denial is not passed on. The call does not run, and the model reads "No approval response provided". The same holds when a stored step has no approval request for the call. Let the approval request name the call by its own id.
- When the list of approval requests in a stored step holds a null, a request that would act on the answers ends in a PHP error before any tool runs. Store only approval requests in that list.
- Keep approval ids as text, exactly as the request gave them. An id that is handled as a number can lose digits: a denial may then not count, and an approval may count for another request.
- When two steps have a call with the same `id` and the earlier call already has its output, a further result with both ids of the earlier call, stored after the later step, counts for the later call: that call does not run, and with providers that are not sent the second id the model reads the result as its own. Store each result once, directly after its step.
- A late no to an earlier request does not stop a later request under a different call id or with other arguments. Deny the later request itself if its call must not run. Answer or close the earlier request before your app lets the model ask again.
- In two more cases a late no to an earlier question does not stop the same call in a later step. The first: the earlier call has a stored result, and the approval id of its question was used again in another request, which was approved before the later step. The second: the result of the earlier call was lost after a yes, and the call was then denied with a reason. Prism then stores `Tool call has no stored result, it may have run`, followed by the reason, and a second, late no is passed over. Use each approval id in one approval request only. Deny the later request itself if its call must not run.
- On Gemini, Vertex AI and Ollama, results are matched to calls by tool name and order. When a step calls one tool several times, no approved tool would run, an earlier call has no stored result and a later one has, and Prism adds no refusal in that request, the model reads the result of the later call at the earlier one. This holds for a call a person refused as well: the refused call does not run, but the model reads another call's output as its result. The model can also read a result at the wrong call when one call has more than one stored result, or when the ids and arguments do not show which call each result belongs to. Store the refusal as the result of the refused call, or offer the tool with its approval in that request. Store one result for each call, with the id and tool name of its own call.
- If your app uses Prism without `particle-academy/prism-harness`, store the result of an approved tool, with the ids of its call, before you send the conversation again. An error after the tool ran does not undo it. In a stream the result comes in a `ToolResultEvent`; otherwise let the tool store it. Such an error can come from the provider, a timeout or the network, from an HTTP client option that cannot be used (such as a certificate file that does not exist), from the cache store when `cacheStablePrefix` is on for Gemini or Vertex AI, from a listener of your app, from another tool of the same step, or from a later step of the same request, such as the step limit in a stream on Azure.
- Before an approved tool runs, Prism checks what it can of the request, not everything. Some errors are found only when the request is sent, for example: tools, schemas, messages or options nested close to 512 levels deep; on Azure v1, a stream that cannot be opened, or the stream deadline when an Azure provider class of your app builds its own HTTP client; and `withMaxSteps(0)` when a stream handler of your app has its own `processStream()` that calls Prism's.
- A custom provider that does not extend one of Prism's provider classes is not checked for its tool choice and tools before an approved tool runs, also when its handler extends one of Prism's. A handler that extends none of Prism's is not checked for its stream settings either.
- When an approved tool would run in a stream, a handler of your app that extends one of Prism's stream handlers needs `withMaxSteps()` of at least 1, also when it counts steps in its own way in `handle()` or, on Azure, in `processV1NativeStream()`. With 0 the request is refused and no approved tool runs. This does not apply to a handler with its own `processStream()`, or to one that extends the stream handler of Anthropic, OpenRouter, Requesty or the OpenAI Responses format.

## Code of Conduct

While we aren't affiliated with Laravel, we follow the Laravel [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct). We expect you to abide by these guidelines as well.

## Authors

This library is created by [TJ Miller](https://tjmiller.me) with contributions from the [Open Source Community](https://github.com/prism-php/prism/graphs/contributors).

## License

The MIT License (MIT). Please see [License File](LICENSE) for more information.
