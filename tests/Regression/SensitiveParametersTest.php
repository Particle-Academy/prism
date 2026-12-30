<?php

declare(strict_types=1);

use Prism\Prism\Facades\Prism;
use Prism\Prism\PrismManager;

// A parameter whose value can hold a key, a header or a credential has the
// attribute SensitiveParameter, so that the value is in no stack trace. The
// names and types below say which parameters that are. A new parameter with
// such a name gets the attribute, or stands in the exceptions with a reason.

/** Client options, provider settings, headers and credentials, where the type takes an array. */
const SENSITIVE_ARRAYS = [
    'clientOptions', 'config', 'configured', 'credentials', 'entry', 'headers', 'minted', 'mintedCredential', 'options', 'override', 'overrides', 'providerConfig',
];

/** Keys and tokens, and urls, which can hold a user and a password, where the type takes a string. */
const SENSITIVE_STRINGS = ['accessToken', 'apiKey', 'baseUrl', 'endpoint', 'key', 'location', 'password', 'secret', 'token', 'url'];

/** What has one of these names and is something else. A closure is named {closure}. */
const SENSITIVE_NOT = [
    'Tool::withEnumParameter $options' => 'the values a parameter of a tool can have',
    'EnumSchema::__construct $options' => 'the values a field can have',
    'ProviderTool::__construct $options' => 'settings of a tool, sent in the body of the request',
    'PrismRequest::withProviderOptions $options' => 'fields of the body of the request',
    'HasProviderOptions::withProviderOptions $options' => 'fields of the body of the request',
    'CopiesWithProviderOptions::copyWithProviderOptions $options' => 'fields of the body of the request',
    'StoredEntries::standIns $entry' => 'an entry of a stored conversation',
    'StoredEntries::{closure} $entry' => 'an entry of a stored conversation',
    'PrismManager::createCompatibleProvider $key' => 'the name of the provider',
    'MapsUsage::reportedTokenCount $key' => 'the name of a field',
    'DeadlineStream::getMetadata $key' => 'the name of a field',
    'CallUses::ids $key' => 'the name of a field',
    'CachedContentScope::createFor $key' => 'a hash that names an entry of the cache',
    'CachedContentScope::guard $key' => 'a hash that names an entry of the cache',
    'LateResults::{closure} $key' => 'a position in a list',
    'MessageFields::{closure} $key' => 'a position in a list',
    'ToolCallIds::{closure} $key' => 'the id of a call',
];

function sensitiveByName(string $name, string $type): bool
{
    return (in_array($name, SENSITIVE_ARRAYS, true) && preg_match('/\b(array|mixed)\b/', $type) === 1)
        || (in_array($name, SENSITIVE_STRINGS, true) && preg_match('/\b(string|mixed)\b/', $type) === 1);
}

/** @return iterable<string, string> each file of the source, by the class it holds */
function sensitiveFiles(): iterable
{
    $source = dirname(__DIR__, 2).DIRECTORY_SEPARATOR.'src'.DIRECTORY_SEPARATOR;

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() === 'php') {
            yield 'Prism\\Prism\\'.str_replace(['/', '\\'], '\\', substr((string) $file->getPathname(), strlen($source), -4)) => (string) $file->getPathname();
        }
    }
}

/**
 * The parameters of this class with one of the names, each with whether it has
 * the attribute. A method that comes from a trait is read at the trait.
 *
 * @return array<string, bool>
 */
function sensitiveInClass(ReflectionClass $class, string $as): array
{
    $found = [];

    foreach ($class->getMethods() as $method) {
        if ($method->getDeclaringClass()->getName() !== $class->getName()) {
            continue;
        }

        if ($method->getFileName() !== $class->getFileName()) {
            continue;
        }

        foreach ($method->getParameters() as $parameter) {
            if (sensitiveByName($parameter->getName(), (string) $parameter->getType())) {
                $found["{$as}::{$method->getName()} \${$parameter->getName()}"] = $parameter->getAttributes(SensitiveParameter::class) !== [];
            }
        }
    }

    return $found;
}

/**
 * The same for the closures in a source text, which reflection does not reach.
 * Closures of one class count as one: one without the attribute is enough.
 *
 * @return array<string, bool>
 */
function sensitiveInClosures(string $code, string $as): array
{
    $found = [];
    $tokens = array_values(array_filter(PhpToken::tokenize($code), fn (PhpToken $token): bool => ! $token->isIgnorable()));

    foreach ($tokens as $at => $token) {
        if (! $token->is([T_FN, T_FUNCTION])) {
            continue;
        }

        $at += ($tokens[$at + 1]->text ?? '') === '&' ? 2 : 1;

        // One with a name is a method.
        if (($tokens[$at]->text ?? '') !== '(') {
            continue;
        }

        $depth = 0;
        $parts = [''];

        for (; isset($tokens[$at]); $at++) {
            $text = $tokens[$at]->text;

            if ($depth === 1 && $text === ',') {
                $parts[] = '';

                continue;
            }

            $depth += match ($text) {
                '(', '[', '#[' => 1,
                ')', ']' => -1,
                default => 0,
            };

            if ($depth === 0) {
                break;
            }

            $parts[array_key_last($parts)] .= $text.' ';
        }

        foreach ($parts as $part) {
            // The type stands before the name, what comes after it is the default.
            if (preg_match('/^(.*?)\$(\w+)/s', $part, $match) === 1 && sensitiveByName($match[2], $match[1])) {
                $name = "{$as}::{closure} \${$match[2]}";
                $found[$name] = ($found[$name] ?? true) && str_contains($match[1], 'SensitiveParameter');
            }
        }
    }

    return $found;
}

/** @return array<string, bool> */
function sensitiveInTheSource(): array
{
    $found = [];
    $add = function (array $more) use (&$found): void {
        foreach ($more as $name => $has) {
            $found[$name] = ($found[$name] ?? true) && $has;
        }
    };

    foreach (sensitiveFiles() as $class => $file) {
        $short = substr($class, (int) strrpos($class, '\\') + 1);

        $code = (string) file_get_contents($file);

        // The file of the helpers and that of the routes hold no class.
        if (preg_match("/^((final|abstract|readonly) )*(class|trait|interface|enum) {$short}[^A-Za-z0-9_]/m", $code) === 1) {
            $add(sensitiveInClass(new ReflectionClass($class), $short));
        }

        $add(sensitiveInClosures($code, $short));
    }

    // The manager that Prism::fake() puts in place has no name of its own.
    Prism::fake();
    $add(sensitiveInClass(new ReflectionClass(app(PrismManager::class)), 'Prism::fake()'));

    return $found;
}

it('has the attribute on every parameter that can hold a key, a header or a credential', function (): void {
    $found = sensitiveInTheSource();
    $without = array_keys(array_filter($found, fn (bool $has): bool => ! $has));

    expect(array_values(array_diff($without, array_keys(SENSITIVE_NOT))))->toBe([])
        // The places it is known to stand in were read.
        ->and($found)->toHaveKeys([
            'ReplayPreflight::check $clientOptions', 'StreamDeadline::secondsFrom $options', 'StreamDeadline::{closure} $options', 'PrismManager::resolve $providerConfig',
            'OpenAI::__construct $apiKey', 'OpenAI::client $options', 'Vertex::generateJwtToken $credentials', 'ConfiguresClient::withClientOptions $options',
            'Prism::fake()::resolve $providerConfig',
        ]);
});

it('has no exception that is not needed', function (): void {
    $without = array_filter(sensitiveInTheSource(), fn (bool $has): bool => ! $has);

    expect(array_values(array_diff(array_keys(SENSITIVE_NOT), array_keys($without))))->toBe([]);
});

it('finds a parameter without the attribute', function (): void {
    $class = new class
    {
        public function open(array $clientOptions, #[SensitiveParameter] array $config, ?string $token, int $key): void {}
    };
    $code = '<?php $a = static fn (Request $request, array $options = []) => 1; $b = function (#[\SensitiveParameter] array $config, int $key): void {};';

    expect(sensitiveInClass(new ReflectionClass($class), 'Own'))->toBe(['Own::open $clientOptions' => false, 'Own::open $config' => true, 'Own::open $token' => false])
        ->and(sensitiveInClosures($code, 'Own'))->toBe(['Own::{closure} $options' => false, 'Own::{closure} $config' => true]);
});
