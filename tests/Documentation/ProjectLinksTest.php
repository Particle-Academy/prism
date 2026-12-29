<?php

declare(strict_types=1);

it('sends nobody to an address this project does not run', function (string $path): void {
    $root = dirname(__DIR__, 2).'/';
    $files = is_file($root.$path)
        ? [new SplFileInfo($root.$path)]
        : new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.$path, FilesystemIterator::SKIP_DOTS));
    $found = [];

    foreach ($files as $file) {
        if (in_array($file->getExtension(), ['php', 'md', 'mts', 'json'], true)
            && preg_match('/echolabs\.dev|prismphp\.com|github\.com\/echolabsdev/', (string) file_get_contents($file->getPathname())) === 1) {
            $found[] = $file->getPathname();
        }
    }

    expect($found)->toBe([]);
})->with([
    'composer.json',
    'README.md',
    'src',
    'resources',
    'docs/.vitepress/config.mts',
    'docs/core-concepts',
    'docs/providers',
]);
