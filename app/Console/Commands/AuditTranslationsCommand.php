<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Lang;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use Symfony\Component\Finder\Finder;

final class AuditTranslationsCommand extends Command
{
    protected $signature = 'translations:audit
        {--locale=* : Locales to check (defaults to en and fa)}
        {--path=* : Source directories relative to the project root (defaults to app, bootstrap, config, database, resources/views, and routes)}
        {--show-dynamic : List calls whose keys cannot be determined statically}';

    protected $description = 'Report missing or blank translation keys without using locale fallback';

    public function handle(): int
    {
        $locales    = array_unique($this->option('locale') ?: ['en', 'fa']);
        $paths      = $this->option('path') ?: ['app', 'bootstrap', 'config', 'database', 'resources/views', 'routes'];
        $references = [];

        foreach ($this->sourceKeys($paths) as [$key, $location]) {
            if ($key === null) {
                if ($this->option('show-dynamic')) {
                    $this->warn('Dynamic key: '.$location);
                }

                continue;
            }

            $references[$key] ??= $location;
        }

        foreach ($this->catalogKeys() as $key => $location) {
            $references[$key] ??= $location;
        }

        ksort($references, SORT_STRING);
        $missing = [];
        $groups  = [];
        $loader  = Lang::getLoader();

        foreach ($locales as $locale) {
            $json = $loader->load($locale, '*', '*');

            foreach ($references as $key => $location) {
                $key  = (string) $key;
                $line = $json[$key] ?? null;

                if ($line === null) {
                    [$namespace, $group, $item] = Lang::parseKey($key);
                    $groups[$locale][$namespace][$group] ??= $loader->load($locale, $group, $namespace);
                    $line = Arr::get($groups[$locale][$namespace][$group], $item);
                }

                if (! $this->hasText($line)) {
                    $missing[] = [$locale, $key, $location];
                }
            }
        }

        if ($missing === []) {
            $this->info('No missing translations found.');

            return self::SUCCESS;
        }

        $this->table(['Locale', 'Missing key', 'Reference'], $missing);

        return self::FAILURE;
    }

    private function hasText(mixed $line): bool
    {
        if (is_array($line)) {
            return array_any($line, $this->hasText(...));
        }

        return is_string($line) && mb_trim($line) !== '';
    }

    /**
     * @param  list<string>  $paths
     * @return iterable<array{?string, string}>
     */
    private function sourceKeys(array $paths): iterable
    {
        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $finder = new NodeFinder;
        $files  = Finder::create()->files()->name('*.php')->exclude(['cache', 'vendor'])
            ->in(array_map(base_path(...), $paths))->sortByName();

        foreach ($files as $file) {
            $path     = $file->getPathname();
            $location = mb_substr($path, mb_strlen(base_path()) + 1);
            $blade    = str_ends_with($path, '.blade.php');
            $php      = $blade ? Blade::compileString($file->getContents()) : $file->getContents();

            foreach ($finder->find($parser->parse($php) ?? [], $this->isTranslationCall(...)) as $call) {
                $arguments = $call->args;

                if ($call instanceof Expr\MethodCall && mb_strtolower($call->name->toString()) === 'translate') {
                    $arguments = $call->var->args;
                }

                $argument = array_find($arguments, static fn (Node $arg): bool => $arg instanceof Arg && $arg->name?->toString() === 'key')
                    ?? ($arguments[0] ?? null);

                if ($argument instanceof Arg && $argument->name !== null && $argument->name->toString() !== 'key') {
                    continue;
                }

                if ($argument === null) {
                    continue;
                }

                yield [
                    $argument instanceof Arg && ! $argument->unpack ? $this->literalKey($argument->value) : null,
                    $blade ? $location : $location.':'.$call->getStartLine(),
                ];
            }
        }
    }

    private function isTranslationCall(Node $node): bool
    {
        if ($node instanceof Expr\FuncCall && $node->name instanceof Name) {
            return in_array(mb_strtolower($node->name->toString()), ['__', 'trans', 'trans_choice'], true);
        }

        if ($node instanceof Expr\StaticCall && $node->class instanceof Name && $node->name instanceof Identifier) {
            return mb_strtolower($node->class->getLast()) === 'lang'
                && in_array(mb_strtolower($node->name->toString()), ['get', 'choice'], true);
        }

        if (! $node instanceof Expr\MethodCall || ! $node->name instanceof Identifier || ! $node->var instanceof Expr\FuncCall) {
            return false;
        }

        $method = mb_strtolower($node->name->toString());

        if ($method === 'translate' && $node->var->name instanceof Expr\Variable && $node->var->name->name === 'fail') {
            return true;
        }

        // Blade compiles @lang and @choice to calls on app('translator').
        return in_array($method, ['get', 'choice'], true)
            && $node->var->name instanceof Name && $node->var->name->toString() === 'app'
            && ($argument = $node->var->args[0] ?? null) instanceof Arg
            && $this->literalKey($argument->value) === 'translator';
    }

    private function literalKey(Expr $expression): ?string
    {
        if ($expression instanceof Node\Scalar\String_) {
            return $expression->value;
        }

        if ($expression instanceof Expr\BinaryOp\Concat) {
            $left  = $this->literalKey($expression->left);
            $right = $this->literalKey($expression->right);

            return $left !== null && $right !== null ? $left.$right : null;
        }

        return null;
    }

    /** @return iterable<string, string> */
    private function catalogKeys(): iterable
    {
        foreach (File::glob(lang_path('*/*.php')) as $file) {
            $group = pathinfo($file, PATHINFO_FILENAME);

            foreach (Arr::dot(File::getRequire($file)) as $key => $value) {
                if ($value !== []) {
                    yield $group.'.'.$key => mb_substr($file, mb_strlen(base_path()) + 1);
                }
            }
        }

        foreach (File::glob(lang_path('*.json')) as $file) {
            foreach (json_decode(File::get($file), true, flags: JSON_THROW_ON_ERROR) as $key => $value) {
                yield $key => mb_substr($file, mb_strlen(base_path()) + 1);
            }
        }
    }
}
