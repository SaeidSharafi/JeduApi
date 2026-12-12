<?php

declare(strict_types=1);

/**
 * A Data class that reads an aggregate attribute directly is a trap for every
 * other endpoint that shares it.
 *
 * Aggregates such as `capacity_total` or `published_options_count` are not
 * columns: a query supplies them through withSum/withCount/withMin/withMax/
 * withAvg, and they only exist on models that query produced. Reading one with
 * getAttribute() or as a magic property throws MissingAttributeException on any
 * caller that did not select it — `ProductListItemData` is also built by the
 * related-products endpoint, which never loads option aggregates.
 *
 * The supported read is the guarded one:
 *
 *     $attributes = $product->getAttributes();
 *
 *     if (! array_key_exists('capacity_total', $attributes)) {
 *         return null;
 *     }
 *
 * Real columns stay readable as usual; only names that a query aliases are
 * covered here.
 */

/**
 * Every alias a query defines through withCount/withSum/withMin/withMax/withAvg.
 *
 * @return array<string, list<string>> alias => files that define it
 */
function aggregateAliasOwners(): array
{
    $appRoot  = dirname(__DIR__, 2).'/app';
    $aliases  = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($appRoot, FilesystemIterator::SKIP_DOTS),
    );

    foreach ($iterator as $file) {
        if (! $file instanceof SplFileInfo || $file->getExtension() !== 'php') {
            continue;
        }

        $contents = (string) file_get_contents($file->getPathname());

        if (preg_match('/\bwith(Count|Sum|Min|Max|Avg)\s*\(/', $contents) !== 1) {
            continue;
        }

        if (preg_match_all('/\bas\s+([A-Za-z_][A-Za-z0-9_]*)/', $contents, $matches) < 1) {
            continue;
        }

        foreach (array_unique($matches[1]) as $alias) {
            $aliases[$alias][] = str_replace($appRoot.'/', '', $file->getPathname());
        }
    }

    return $aliases;
}

/**
 * Data classes that read one of those aliases without the existence guard.
 *
 * @param  array<string, list<string>>  $aliases
 * @return list<string>
 */
function unsafeAggregateReads(array $aliases): array
{
    $dataRoot = dirname(__DIR__, 2).'/app/Data';
    $names    = array_keys($aliases);

    if ($names === []) {
        return [];
    }

    $alternation = implode('|', array_map(static fn (string $name): string => preg_quote($name, '/'), $names));
    $iterator    = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dataRoot, FilesystemIterator::SKIP_DOTS),
    );

    $violations = [];

    foreach ($iterator as $file) {
        if (! $file instanceof SplFileInfo || $file->getExtension() !== 'php') {
            continue;
        }

        $contents = (string) file_get_contents($file->getPathname());
        $lines    = preg_split('/\R/', $contents) ?: [];

        foreach ($lines as $index => $line) {
            // getAttribute('aggregate') and $model->aggregate, but a method call
            // (->aggregate()) belongs to the model, not to a query alias.
            $direct = preg_match(
                '/->\s*getAttribute\s*\(\s*[\'"](?:'.$alternation.')[\'"]/',
                $line,
            ) === 1;
            $magic = preg_match(
                '/->\s*(?:'.$alternation.')\b(?!\s*\()/',
                $line,
            ) === 1;

            if (! $direct && ! $magic) {
                continue;
            }

            $relative     = str_replace(dirname(__DIR__, 2).'/', '', $file->getPathname());
            $violations[] = $relative.':'.($index + 1).' reads an aggregate without getAttributes() + array_key_exists()';
        }
    }

    return $violations;
}

it('reads query aggregates in Data classes only through the guarded accessor', function (): void {
    $aliases = aggregateAliasOwners();

    expect($aliases)->not->toBe([], 'no withSum/withCount aliases were found — the scan is broken');

    expect(unsafeAggregateReads($aliases))->toBe([]);
});
