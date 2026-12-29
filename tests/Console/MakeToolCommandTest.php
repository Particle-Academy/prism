<?php

declare(strict_types=1);

namespace Tests\Console;

use App\Tools\AdderTool;
use Illuminate\Support\Facades\File;

function generatedTool(string $class): string
{
    return File::get(app_path("Tools/{$class}.php"));
}

afterEach(function (): void {
    File::deleteDirectory(app_path('Tools'));
    File::delete(base_path('stubs/prism-tool.stub'));
});

it('generates a tool without parameters', function (): void {
    $this->artisan('make:prism-tool', ['name' => 'SearchTool'])->assertSuccessful();

    expect(generatedTool('SearchTool'))
        ->toContain('namespace App\Tools;')
        ->toContain('class SearchTool extends Tool')
        ->toContain("->as('search')")
        ->toContain('public function __invoke(): string');
});

it('names the tool after its class', function (string $class, string $name): void {
    $this->artisan('make:prism-tool', ['name' => $class])->assertSuccessful();

    expect(generatedTool($class))->toContain("->as('{$name}')");
})->with([
    ['WebSearchTool', 'web_search'],
    ['WeatherLookup', 'weather_lookup'],
    ['ToolboxSearch', 'toolbox_search'],
]);

it('generates the parameters and matching arguments, optional ones last', function (): void {
    $this->artisan('make:prism-tool', [
        'name' => 'SearchTool',
        '--description' => 'Search the web for current events',
        '--parameter' => [
            'limit:integer?:How many results to return',
            'query:string:What to search for',
            'scope:enum(Web, News):Which index to search',
            'min_score:number',
            'exact:boolean?',
        ],
    ])->assertSuccessful();

    expect(generatedTool('SearchTool'))
        ->toContain(<<<'PHP'
                    ->for('Search the web for current events')
                    ->withStringParameter('query', 'What to search for')
                    ->withEnumParameter('scope', 'Which index to search', ['Web', 'News'])
                    ->withNumberParameter('min_score', 'Min Score')
                    ->withNumberParameter('limit', 'How many results to return', required: false)
                    ->withBooleanParameter('exact', 'Exact', required: false);
        PHP)
        ->toContain('public function __invoke(string $query, string $scope, float $min_score, ?int $limit = null, ?bool $exact = null): string');
});

it('generates a tool that Prism can call', function (): void {
    $this->artisan('make:prism-tool', [
        'name' => 'AdderTool',
        '--description' => "Add two of the user's \\int numbers",
        '--parameter' => ['left:integer', 'right:integer'],
    ])->assertSuccessful();

    File::replaceInFile("return '';", 'return (string) ($left + $right);', app_path('Tools/AdderTool.php'));

    require app_path('Tools/AdderTool.php');

    $tool = new AdderTool;

    expect($tool->name())->toBe('adder')
        ->and($tool->description())->toBe("Add two of the user's \\int numbers")
        ->and($tool->requiredParameters())->toBe(['left', 'right'])
        ->and($tool->handle(left: 2, right: 3))->toBe('5');
});

it('refuses parameters it cannot generate', function (string ...$parameters): void {
    $this->artisan('make:prism-tool', ['name' => 'SearchTool', '--parameter' => $parameters])->assertFailed();

    expect(File::exists(app_path('Tools/SearchTool.php')))->toBeFalse();
})->with([
    ['tags:array'],
    ['when:datetime'],
    ['scope:enum'],
    ['scope:enum()'],
    [':string'],
    ['my-param:string'],
    ['this:string'],
    ['userId:integer', 'user_id:string'],
]);

it('refuses a class name that leaves no name for the tool', function (string $class): void {
    $this->artisan('make:prism-tool', ['name' => $class])->assertFailed();

    expect(File::exists(app_path("Tools/{$class}.php")))->toBeFalse();
})->with(['Tool', 'tool', 'Search/Tool']);

it('uses the published stub', function (): void {
    File::ensureDirectoryExists(base_path('stubs'));
    File::put(base_path('stubs/prism-tool.stub'), '<?php // {{ class }} is {{ toolName }}');

    $this->artisan('make:prism-tool', ['name' => 'SearchTool'])->assertSuccessful();

    expect(generatedTool('SearchTool'))->toContain('// SearchTool is search');
});
