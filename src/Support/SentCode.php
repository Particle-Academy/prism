<?php

declare(strict_types=1);

namespace Prism\Prism\Support;

use Laravel\SerializableClosure\Support\ReflectionClosure;
use PhpToken;
use ReflectionClass;

/**
 * Whether the code that is sent for a closure is the code of that closure.
 *
 * The serializer writes the code from the source file, for a process that has no namespace and
 * no imports. That text is compared with the function in the file, token by token. Names have to
 * mean the same in both places, and everything else has to be equal. What is not understood here
 * does not count as equal.
 *
 * @internal
 */
class SentCode
{
    private const NAMES = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED];

    private const OPENING = ['(', '[', '{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES, T_ATTRIBUTE];

    private const CLOSING = [')', ']', '}'];

    private const MEMBER_OF = [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON];

    /** Code that depends on where it stands, or that declares something there. */
    private const REFUSED = [T_NAME_RELATIVE, T_ATTRIBUTE, T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE, '$'];

    private const CLASS_WORDS = ['self', 'parent'];

    private const TYPE_WORDS = [...self::CLASS_WORDS, 'int', 'float', 'bool', 'string', 'iterable', 'object', 'mixed', 'void', 'never', 'null', 'false', 'true'];

    /** @var array<string, list<PhpToken>> by file, without spaces and comments */
    private array $files = [];

    public function isExact(ReflectionClosure $sent): bool
    {
        $text = $this->tokens('<?php return '.$sent->getCode().';');
        $file = $this->files[(string) $sent->getFileName()] ??= $this->tokens((string) file_get_contents((string) $sent->getFileName()));
        $starts = array_keys(array_filter($file, fn (PhpToken $token): bool => $token->line === $sent->getStartLine() && $token->is([T_FN, T_FUNCTION])));

        if (count($starts) !== 1) {
            return false;
        }

        $code = $this->cut($file, $starts[0]);

        return $this->saysTheSame($code, array_slice($text, 1, -1), ...$this->placeOf($file, $starts[0]))
            && $this->needsNoOtherObject($code, $sent);
    }

    /** @return list<PhpToken> */
    protected function tokens(string $source): array
    {
        return array_values(array_filter(@PhpToken::tokenize($source, TOKEN_PARSE), fn (PhpToken $token): bool => ! $token->isIgnorable()));
    }

    /**
     * The function that starts here, written as a closure: a method then has no name and no visibility.
     *
     * @param  list<PhpToken>  $file
     * @return list<PhpToken>
     */
    protected function cut(array $file, int $start): array
    {
        $code = $start > 0 && $file[$start - 1]->is(T_STATIC) ? [$file[$start - 1], $file[$start]] : [$file[$start]];
        $isShort = $file[$start]->is(T_FN);
        $inBody = false;
        $depth = 0;

        for ($at = $start + 1; isset($file[$at]); $at++) {
            $token = $file[$at];

            if (! $inBody && $depth === 0 && $token->is(T_STRING) && $file[$at + 1]->is('(')) {
                continue;
            }

            if ($inBody && $isShort && $depth === 0 && $token->is([...self::CLOSING, ',', ';'])) {
                break;
            }

            $code[] = $token;
            $inBody = $inBody || ($depth === 0 && $token->is($isShort ? T_DOUBLE_ARROW : '{'));
            $depth += $this->depthOf($token);

            if ($inBody && ! $isShort && $depth === 0) {
                break;
            }
        }

        return $code;
    }

    protected function depthOf(PhpToken $token): int
    {
        return $token->is(self::OPENING) ? 1 : ($token->is(self::CLOSING) ? -1 : 0);
    }

    /**
     * The namespace and the imports that count at this place of the file.
     *
     * @param  list<PhpToken>  $file
     * @return array{string, array<string, string>}
     */
    protected function placeOf(array $file, int $end): array
    {
        $namespace = '';
        $imports = [];
        $depth = $level = 0;

        for ($at = 0; $at < $end; $at++) {
            if ($file[$at]->is(T_NAMESPACE)) {
                $isNamed = $file[$at + 1]->is(self::NAMES);
                $namespace = $isNamed ? $file[$at + 1]->text.'\\' : '';
                $level = $file[$at + ($isNamed ? 2 : 1)]->is('{') ? 1 : 0;
                $imports = [];
            } elseif ($file[$at]->is(T_USE) && $depth === $level && ($at === 0 || ! $file[$at - 1]->is(')'))) {
                $imports = [...$imports, ...$this->importsOf($file, $at + 1)];
            } else {
                $depth += $this->depthOf($file[$at]);
            }
        }

        return [$namespace, $imports];
    }

    /**
     * @param  list<PhpToken>  $file
     * @return array<string, string> the full names, by kind and alias
     */
    protected function importsOf(array $file, int $at): array
    {
        $imports = [];
        $prefix = $name = $alias = '';
        $ofAll = $kind = $file[$at]->is([T_FUNCTION, T_CONST]) ? $file[$at++]->id : T_CLASS;

        do {
            $token = $file[$at];

            if ($token->is(self::NAMES)) {
                $alias = basename(strtr($token->text, '\\', '/'));
                $name = $file[$at - 1]->is(T_AS) ? $name : $prefix.ltrim($token->text, '\\');
            } elseif ($token->is([T_FUNCTION, T_CONST])) {
                $kind = $token->id;
            } elseif ($token->is('{')) {
                $prefix = $name.'\\';
                $name = '';
            } elseif ($token->is([',', '}', ';'])) {
                if ($name !== '') {
                    $imports[$this->key($kind, $alias)] = $name;
                }

                $name = '';
                $kind = $ofAll;
            }

            $at++;
        } while (! $token->is(';'));

        return $imports;
    }

    /**
     * @param  list<PhpToken>  $code
     * @param  list<PhpToken>  $sent
     * @param  array<string, string>  $imports
     */
    protected function saysTheSame(array $code, array $sent, string $namespace, array $imports): bool
    {
        if (count($code) !== count($sent)) {
            return false;
        }

        $types = $this->typesIn($code);

        foreach ($code as $at => $token) {
            $before = $code[$at - 1] ?? $token;
            $after = $code[$at + 1] ?? $token;

            if ($token->is(self::REFUSED)
                || preg_match('/^__\w+__$/', $token->text) === 1
                || ($token->is(T_CLASS) && ! $before->is(T_DOUBLE_COLON))) {
                return false;
            }

            $kind = match (true) {
                ! $token->is(self::NAMES), $before->is(self::MEMBER_OF) => null,
                isset($types[$at]) => in_array(strtolower($token->text), self::TYPE_WORDS, true) ? null : T_CLASS,
                $before->is([T_NEW, T_INSTANCEOF]), $after->is(T_DOUBLE_COLON) => in_array(strtolower($token->text), self::CLASS_WORDS, true) ? null : T_CLASS,
                $after->is('(') => T_FUNCTION,
                default => in_array(strtolower($token->text), ['true', 'false', 'null'], true) ? null : T_CONST,
            };

            $isSame = $kind === null
                ? $sent[$at]->text === $token->text
                : ltrim($sent[$at]->text, '\\') === $this->nameOf($token, $kind, $namespace, $imports);

            if (! $isSame) {
                return false;
            }
        }

        return true;
    }

    /**
     * What PHP takes the name for at its place.
     *
     * @param  array<string, string>  $imports
     */
    protected function nameOf(PhpToken $token, int $kind, string $namespace, array $imports): string
    {
        if ($token->is(T_NAME_FULLY_QUALIFIED)) {
            return ltrim($token->text, '\\');
        }

        if ($token->is(T_NAME_QUALIFIED)) {
            [$first, $rest] = explode('\\', $token->text, 2);

            return ($imports[$this->key(T_CLASS, $first)] ?? $namespace.$first).'\\'.$rest;
        }

        $import = $imports[$this->key($kind, $token->text)] ?? null;

        if ($import !== null || $kind === T_CLASS) {
            return $import ?? $namespace.$token->text;
        }

        // PHP looks into the namespace first, and then for the global one.
        $exists = $kind === T_FUNCTION ? function_exists(...) : defined(...);

        return $exists($namespace.$token->text) ? $namespace.$token->text : $token->text;
    }

    protected function key(int $kind, string $alias): string
    {
        return $kind.' '.($kind === T_CONST ? $alias : strtolower($alias));
    }

    /**
     * @param  list<PhpToken>  $code
     * @return array<int, true> the places where a name is a type
     */
    protected function typesIn(array $code): array
    {
        $types = [];

        foreach ($code as $start => $function) {
            if (! $function->is([T_FN, T_FUNCTION, T_CATCH])) {
                continue;
            }

            $isType = true;
            $depth = 0;

            for ($at = $start + 1; isset($code[$at]) && ($depth > 0 || ! $code[$at]->is(['{', T_DOUBLE_ARROW])); $at++) {
                $depth += $this->depthOf($code[$at]);
                // A default value follows its variable, up to the next parameter.
                $isType = $depth === 0
                    || ($depth === 1 && $code[$at]->is(','))
                    || ($isType && ! $code[$at]->is(T_VARIABLE));

                if ($isType) {
                    $types[$at] = true;
                }
            }
        }

        return $types;
    }

    /**
     * The serializer sends the object of a closure only when it finds that the code names it.
     *
     * @param  list<PhpToken>  $code
     */
    protected function needsNoOtherObject(array $code, ReflectionClosure $sent): bool
    {
        if ($sent->isBindingRequired()) {
            return true;
        }

        $object = $sent->getClosureThis();
        $class = $object === null ? null : new ReflectionClass($object);

        foreach ($code as $at => $token) {
            if ($token->is('$this')) {
                return false;
            }
            if (! $class instanceof ReflectionClass) {
                continue;
            }
            if (! $token->is(T_DOUBLE_COLON)) {
                continue;
            }

            // [self::class, 'method'] may name a method of the object.
            if (strtolower($code[$at + 1]->text) === 'class' && ($code[$at + 2] ?? $token)->is(',') && ($code[$at - 2] ?? $token)->is('[')) {
                return false;
            }

            if (! ($code[$at + 2] ?? $token)->is('(')) {
                continue;
            }

            // Without its object, self::method() is a static call.
            $method = $code[$at + 1]->text;

            if (! $code[$at + 1]->is(T_STRING)
                || ($class->hasMethod($method) ? ! $class->getMethod($method)->isStatic() : $class->hasMethod('__callStatic'))) {
                return false;
            }
        }

        return true;
    }
}
