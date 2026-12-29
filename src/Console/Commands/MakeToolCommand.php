<?php

declare(strict_types=1);

namespace Prism\Prism\Console\Commands;

use Illuminate\Console\GeneratorCommand;
use Illuminate\Support\Str;

class MakeToolCommand extends GeneratorCommand
{
    protected const PARAMETER_TYPES = [
        'string' => ['string', 'withStringParameter'],
        'number' => ['float', 'withNumberParameter'],
        'integer' => ['int', 'withNumberParameter'],
        'boolean' => ['bool', 'withBooleanParameter'],
        'enum' => ['string', 'withEnumParameter'],
    ];

    /**
     * @var string
     */
    protected $signature = 'make:prism-tool
        {name : The name of the tool class}
        {--d|description= : What the tool is for. The model reads this to decide when to call it}
        {--p|parameter=* : A parameter as name:type[:description]. Types: string, number, integer, boolean, enum(a,b,c). End the type with ? to make it optional}
        {--f|force : Create the class even if the tool already exists}';

    /**
     * @var string
     */
    protected $description = 'Create a new Prism tool class';

    /**
     * @var string
     */
    protected $type = 'Tool';

    protected function getStub(): string
    {
        $customStub = $this->laravel->basePath('stubs/prism-tool.stub');

        return file_exists($customStub) ? $customStub : __DIR__.'/../../../stubs/prism-tool.stub';
    }

    /**
     * @param  string  $rootNamespace
     */
    protected function getDefaultNamespace($rootNamespace): string
    {
        return $rootNamespace.'\Tools';
    }

    /**
     * @param  string  $name
     */
    protected function buildClass($name): string
    {
        if (strtolower(class_basename($name)) === 'tool') {
            $this->fail('A tool class cannot be called Tool. Use a name like SearchTool.');
        }

        /** @var array<int, string> $specs */
        $specs = $this->option('parameter');

        /** @var string|null $description */
        $description = $this->option('description');

        // PHP does not accept a required argument after an optional one
        [$optional, $required] = collect($specs)
            ->map($this->parseParameter(...))
            ->partition(fn (array $parameter): bool => $parameter['optional']);

        $parameters = $required->concat($optional);

        if (($duplicates = $parameters->pluck('name')->duplicates())->isNotEmpty()) {
            $this->fail("There is more than one parameter called [{$duplicates->first()}].");
        }

        return str_replace(
            ['{{ toolName }}', '{{ description }}', '{{ parameters }}', '{{ arguments }}'],
            [
                $this->toolName($name),
                $this->quote($description ?: 'Describe when the model should use this tool.'),
                $parameters->map(fn (array $parameter): string => "\n            ".$parameter['call'])->implode(''),
                $parameters->pluck('argument')->implode(', '),
            ],
            parent::buildClass($name),
        );
    }

    /**
     * The name the model sees: `SearchTool` becomes `search`.
     */
    protected function toolName(string $class): string
    {
        return Str::snake(Str::chopEnd(class_basename($class), 'Tool'));
    }

    /**
     * @return array{name: string, optional: bool, argument: string, call: string}
     */
    protected function parseParameter(string $spec): array
    {
        [$name, $type, $description] = array_pad(explode(':', $spec, 3), 3, '');

        $name = Str::snake(trim($name));

        if (preg_match('/^(?!this$)[a-z_]\w*$/i', $name) !== 1) {
            $this->fail("The parameter [{$spec}] needs a name that is valid in PHP. Expected name:type[:description].");
        }

        $type = trim($type) ?: 'string';
        $optional = str_ends_with($type, '?');
        $type = rtrim($type, '?');
        $options = [];

        if (preg_match('/^enum\((.+)\)$/', $type, $matches) === 1) {
            $type = 'enum';
            $options = array_map(fn (string $option): string => $this->quote(trim($option)), explode(',', $matches[1]));
        }

        if (! isset(self::PARAMETER_TYPES[$type]) || ($type === 'enum' && $options === [])) {
            $this->fail("The parameter [{$spec}] has a type that is not supported. Use string, number, integer, boolean or enum(a,b,c). For arrays and objects, add the parameter to the class yourself.");
        }

        [$phpType, $method] = self::PARAMETER_TYPES[$type];

        return [
            'name' => $name,
            'optional' => $optional,
            'argument' => $optional ? "?{$phpType} \${$name} = null" : "{$phpType} \${$name}",
            'call' => sprintf(
                "->%s('%s', %s%s%s)",
                $method,
                $name,
                $this->quote(trim($description) ?: Str::headline($name)),
                $options === [] ? '' : ', ['.implode(', ', $options).']',
                $optional ? ', required: false' : '',
            ),
        ];
    }

    protected function quote(string $value): string
    {
        return "'".addcslashes($value, "'\\")."'";
    }
}
