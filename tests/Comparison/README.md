# Comparing two versions of Prism

This runs the same made-up conversations through two checkouts of Prism and shows every difference in what comes out. It's meant for changes to the generation loop, where a provider's tests can pass while one of the other ten behaves in another way.

**A run without differences only shows that the two versions agree, not that either is right.** A bug that both have doesn't show up.

## Running it

Give it two folders with a checkout. Only `src` and `config` are used from them, the rest comes from the `vendor` folder of the checkout you run it from.

```bash
git worktree add ../prism-main main

php tests/Comparison/compare.php ../prism-main .
```

That takes about a minute. It exits with 0 when nothing differs, 1 when something does and 2 when it couldn't run.

| Option | |
|---|---|
| `--providers=groq,xai` | Default: all |
| `--modes=text,stream` | `text`, `structured`, `stream` and `cut`. Default: all |
| `--cases=500` | Cases per provider and mode. `cut` always runs all of its cases |
| `--seed=1` | The same seed gives the same cases, another seed gives other ones |
| `--parallel=2` | PHP processes at the same time |
| `--accepted=file.json` | Differences that are intended |
| `--case=groq/text/12` | Runs one case and prints everything about it. Use the same `--seed` |

For a change to the loop itself, run more cases and a few seeds:

```bash
php tests/Comparison/compare.php ../prism-main . --cases=15000 --parallel=4
```

## Reading the result

Differences are grouped by kind, with the smallest case of each:

```
* requests: fewer are sent
  3 cases: groq text (2), mistral text (1)
  with: exception: PrismException is no longer thrown (1), ...
  smallest: --case=groq/text/140 {"max_steps":3,"tools":true,"tool_choice":"any"}
    base: 2
    head: 1
```

A case counts once, under the first thing that differs, because that often causes the rest. What else differs in those cases is behind `with`.

## Accepted differences

Put the differences you want in a JSON file, so that only new ones are left. `accepted.example.json` is the list for #1095.

```json
[
    {
        "difference": "events: StepStartEvent is *",
        "providers": ["groq"],
        "modes": ["stream"],
        "when": {"max_steps": 1},
        "reason": "Shown in the result."
    }
]
```

Only `difference` is required, and `*` matches anything. `when` compares the settings of a case, which are printed behind `smallest`. Add `"whole_case": true` to accept everything else in a case too when this is its first difference. Keep entries narrow: what they match isn't shown anymore.

## What it covers

- Anthropic, DeepSeek, Gemini, Groq, Mistral, Ollama, OpenAI, OpenRouter, Perplexity, xAI and Z
- `asText()`, `asStructured()` and `asStream()`, with one to four answers from the provider
- Tools that work, fail, throw, run concurrently or don't exist, none or several in one step, with ids that are missing or the same, and with broken arguments
- Step limits from 0 to 4, a forced tool choice, a conversation that is resumed, a consumer that stops reading a stream
- Reasoning, refusals, usage in different places, unusual finish reasons, HTTP errors, errors in a 200, empty answers, rate limit headers, chunks that are split anywhere
- `cut`: streams that end after every event and in the middle of every event, in the first, second and third step

It compares the requests, the tools that ran with their arguments and order, the stream events, the response or the exception, and the request that follows when the conversation goes on from `$response->messages`.

## What it doesn't cover

- **Real providers.** No request leaves the machine, and there are no keys. The answers are written by hand from each provider's format, so a provider that answers in another way isn't noticed.
- **Tool approval and client-executed tools**, which Prism doesn't have yet. To add them, give `Scenario::random()` a setting for it and use it in `Runner`. The checkout you compare with has to know the feature too.
- **Concurrent tools in other processes.** Tools always run with the `sync` driver, because calls in another process can't be recorded.
- Images, documents and other media, the citations of Anthropic and OpenAI, embeddings, audio, batches and files, and broadcasting or the response adapters for streams.
- How long something takes, and how chunks arrive over time. A stream is complete before Prism reads it.

Ids that Prism makes up are replaced, and only compared by which of them are equal. Timestamps of stream events are left out.

## The files

| | |
|---|---|
| `compare.php` | The command: starts the workers, compares and reports |
| `worker.php` | Loads Prism from one checkout and runs cases on it |
| `Scenario.php` | Makes up the cases |
| `Replies.php` | Writes the provider's answers in its own format |
| `Runner.php` | Runs a case and records what happens |
| `Differences.php` | Names the differences between two records |
