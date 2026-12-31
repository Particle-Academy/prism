<?php

declare(strict_types=1);

namespace Tests\Fixtures\Concurrency;

use Closure;

/** Handlers whose code depends on where and how it is written. They are kept as text, so that no formatter changes them. */
class WrittenHandlers
{
    /** The same names mean "called" in the namespace of the handlers, and "other" everywhere else. */
    private const SYMBOLS = <<<'CODE'
        <?php
        namespace {
            const HANDLER_NAME = 'other';
            function handler_name(): string { return 'other'; }
            class HandlerNamed { const NAME = 'other'; public function name(): string { return self::NAME; } }
        }
        namespace Written\Far {
            const FAR_NAME = 'called';
            function far_name(): string { return 'called'; }
            class FarNamed { const NAME = 'called'; }
            class FarFailure extends \Exception {}
        }
        namespace Written {
            use Tests\Fixtures\Concurrency\HandlerCases;
            const HANDLER_NAME = 'called';
            const ONLY_NAMESPACED = 'called';
            trait HandlerTrait {}
            function handler_name(): string { return 'called'; }
            class HandlerNamed { const NAME = 'called'; public function name(): string { return self::NAME; } public function handler_name(): string { return self::NAME; } }
            class Methods
            {
                private string $name = 'called';
                static function plain(string $city = ''): string {
                    $undo = function (string $city = ''): string { return HandlerCases::ran('other'); };
                    return HandlerCases::ran('called');
                }
                static public function reversed(string $city = ''): string {
                    $undo = function (string $city = ''): string { return HandlerCases::ran('other'); };
                    return HandlerCases::ran('called');
                }
                function bound(string $city = ''): string {
                    $undo = function (string $city = ''): string { return HandlerCases::ran('other'); };
                    return HandlerCases::ran($this->name);
                }
                public static function written(string $city = ''): string {
                    $undo = function (string $city = ''): string { return HandlerCases::ran('other'); };
                    return HandlerCases::ran('called');
                }
                final protected static function hidden(string $city = ''): string {
                    return HandlerCases::ran('called');
                }
                public static function open(): \Closure { return self::hidden(...); }
                public function inner(): \Closure {
                    return function (string $city = ''): string {
                        return implode('', array_map(function (): string {
                            return HandlerCases::ran($this->name);
                        }, [1]));
                    };
                }
                public function kept(string $city = ''): string { return HandlerCases::ran($this->name); }
                public function chosen(): callable {
                    return function (string $city = ''): string {
                        $method = 'name';
                        return HandlerCases::ran(self::$method());
                    };
                }
                public function named(): callable {
                    return function (string $city = ''): string {
                        return HandlerCases::ran(call_user_func([self::class, 'name']));
                    };
                }
                public function name(): string { return $this->name; }
                public function __call(string $name, array $arguments): string {
                    return HandlerCases::ran($name === 'anything' ? 'called' : 'other');
                }
            }
        }
        CODE;

    private const IMPORTS = <<<'CODE'

        use Tests\Fixtures\Concurrency\{ArrayKeeper, CityService, CityTool, FarCityTool, HandlerCases, Keeper};
        use Laravel\SerializableClosure\SerializableClosure, Written\Far;
        use Written\Far\FarNamed as Distant;
        use function Written\Far\far_name as distant_name;
        use Written\{Methods, function Far\far_name as grouped_name, const Far\FAR_NAME as DISTANT_NAME, Far\FarFailure as Failure};
        use Written\Far as Away;

        CODE;

    /** Another process might read this code in another way. */
    public const HERE = [
        'method without a visibility' => 'Methods::plain(...)',
        'method that is static first' => 'Methods::reversed(...)',
        'method of an object without a visibility' => '(new Methods)->bound(...)',
        'method that is not there' => '(new Methods)->anything(...)',
        'object that only an inner function names' => '(new Methods)->inner()',
        'method of the object by a variable' => '(new Methods)->chosen()',
        'method of the object by its name' => '(new Methods)->named()',
        'file that is included' => 'fn (string $city = ""): string => HandlerCases::ran(is_int(@include "no-file.php") ? "other" : "called")',
        'constant that is global too' => 'fn (string $city = ""): string => HandlerCases::ran(HANDLER_NAME)',
        'constant that is global too, in a default value' => 'fn (string $city = "", string $name = HANDLER_NAME): string => HandlerCases::ran($name)',
        'constant relative to the namespace' => 'fn (string $city = ""): string => HandlerCases::ran(namespace\HANDLER_NAME)',
        'function relative to the namespace' => 'fn (string $city = ""): string => HandlerCases::ran(namespace\handler_name())',
        'class relative to the namespace' => 'fn (string $city = ""): string => HandlerCases::ran(namespace\HandlerNamed::NAME)',
        'function imported among classes' => 'fn (string $city = ""): string => HandlerCases::ran(grouped_name())',
        'object in a default value' => 'fn (string $city = "", HandlerNamed|\HandlerNamed $of = new HandlerNamed()): string => HandlerCases::ran($of->name())',
        'name of the namespace in a default value' => 'fn (string $city = "", string $in = __NAMESPACE__): string => HandlerCases::ran($in === "Written" ? "called" : "other")',
        'name of the class' => 'fn (string $city = ""): string => HandlerCases::ran(__CLASS__ === "" ? "called" : "other")',
        'number of the line' => 'fn (string $city = ""): string => HandlerCases::ran("called".substr(" ".__LINE__, 0, 0))',
        'last arm of a match' => 'match (true) { default => fn (string $city = ""): string => HandlerCases::ran("called") }',
        'first way of a condition' => 'true ? fn (string $city = ""): string => HandlerCases::ran("called") : null',
        'attribute' => '#[Marked] fn (string $city = ""): string => HandlerCases::ran("called")',
        'attribute of a parameter' => 'fn (#[Marked] string $city = ""): string => HandlerCases::ran("called")',
        'class without a name' => 'fn (string $city = ""): string => HandlerCases::ran((new class { public $name = "called"; })->name)',
        'variable by its name' => 'function (string $city = ""): string { $name = "city"; $$name = "called"; return HandlerCases::ran($city); }',
    ];

    /** Every name is known to mean the same in another process. */
    public const THERE = [
        'method with its visibility' => 'Methods::written(...)',
        'method that is not public' => 'Methods::open()',
        'method that uses its object' => '(new Methods)->kept(...)',
        'class of the namespace' => 'fn (string $city = ""): string => HandlerCases::ran(HandlerNamed::NAME)',
        'new object' => 'fn (string $city = ""): string => HandlerCases::ran((new HandlerNamed)->name())',
        'method named like a function' => 'fn (string $city = ""): string => HandlerCases::ran((new HandlerNamed)->handler_name())',
        'name of a trait that a class uses' => 'fn (string $city = ""): string => HandlerCases::ran(HandlerTrait::class === "Written\HandlerTrait" ? "called" : "other")',
        'type of the namespace' => 'fn (string $city = "", ?HandlerNamed $of = null): string => HandlerCases::ran($of?->name() ?? "called")',
        'function that is global too' => 'fn (string $city = ""): string => HandlerCases::ran(handler_name())',
        'constant of the namespace' => 'fn (string $city = ""): string => HandlerCases::ran(ONLY_NAMESPACED)',
        'global function and constant' => 'fn (string $city = ""): string => HandlerCases::ran(PHP_INT_SIZE > 0 && strlen("a") === 1 && true ? "called" : "other")',
        'full name' => 'fn (string $city = ""): string => HandlerCases::ran(\Written\Far\FAR_NAME)',
        'name below an import' => 'fn (string $city = ""): string => HandlerCases::ran(Far\FarNamed::NAME)',
        'name below an import with another name' => 'fn (string $city = ""): string => HandlerCases::ran(Away\FarNamed::NAME)',
        'constants in default values' => 'fn (string $city = "", string $system = PHP_OS_FAMILY, array $of = [M_PI, [PHP_OS]]): string => HandlerCases::ran("called")',
        'import with another name' => 'fn (string $city = ""): string => HandlerCases::ran(Distant::NAME)',
        'import in another case' => 'fn (string $city = ""): string => HandlerCases::ran(distant::NAME)',
        'function with another name' => 'fn (string $city = ""): string => HandlerCases::ran(distant_name())',
        'constant with another name' => 'fn (string $city = ""): string => HandlerCases::ran(DISTANT_NAME)',
        'exception that is caught' => 'function (string $city = ""): string { try { throw new Failure("called"); } catch (Failure|\LogicException $caught) { return HandlerCases::ran($caught instanceof Failure ? $caught->getMessage() : "other"); } }',
        'argument by its name' => 'fn (string $city = ""): string => HandlerCases::ran(handler: implode(separator: "", array: ["call", "ed"]))',
        'text with values' => 'function (string $city = ""): string { $of = (object) ["name" => ["call"]]; return HandlerCases::ran("{$of->name[0]}ed"); }',
    ];

    /** A tool gives its arguments by name. PHP 8.2 cannot do that with a closure of __call(). */
    public const NOT_BY_NAME = PHP_VERSION_ID < 80300 ? ['method that is not there'] : [];

    private const HEADERS = [
        "namespace Written\\Far;\nuse HandlerNamed;\nnamespace Written;IMPORTS\nclass KindNUMBER { use HandlerTrait; }\n\$before = function () use (\$file): object { return new HandlerNamed; };\nreturn [\nLIST\n];",
        "namespace Written {IMPORTS\nreturn [\nLIST\n]; }",
        "namespace Written\\Far { enum KindNUMBER { case One; } }\nnamespace Written {IMPORTS\nenum KindNUMBER { case One; }\nreturn [\nLIST\n]; }",
    ];

    private const GLOBAL_HEADER = "IMPORTS\nuse Written\\Methods as M;\nreturn [\nLIST\n];";

    /** Declares the names in this process, from a file that stays there. */
    public static function declareNames(string $file): void
    {
        if (! function_exists('handler_name')) {
            if (! is_file($file)) {
                file_put_contents($file, self::SYMBOLS);
            }

            require $file;
        }
    }

    /**
     * @param  array<string, string>  $handlers
     * @param  (Closure(): string)|null  $space  what stands between two handlers
     * @return array<string, callable>
     */
    public static function load(string $file, array $handlers, int $header = 0, ?Closure $space = null): array
    {
        $list = '';

        foreach ($handlers as $name => $code) {
            $list .= ($space instanceof Closure ? $space() : "\n")."'{$name}' => {$code},";
        }

        file_put_contents($file, "<?php\n".str_replace(['IMPORTS', 'NUMBER', 'LIST'], [self::IMPORTS, bin2hex(random_bytes(8)), $list], [...self::HEADERS, self::GLOBAL_HEADER][$header]));

        return require $file;
    }

    /** @return array<string, Closure> */
    public static function cases(string $file): array
    {
        // In blocks of namespaces an enum makes the serializer lose the place.
        return [
            ...self::load($file, [...self::HERE, ...self::THERE]),
            ...self::load($file.'.blocks.php', ['class of a second block of namespaces' => self::THERE['class of the namespace']], 2),
        ];
    }

    /** @return list<string> */
    public static function here(): array
    {
        return [...array_keys(self::HERE), 'class of a second block of namespaces'];
    }
}
