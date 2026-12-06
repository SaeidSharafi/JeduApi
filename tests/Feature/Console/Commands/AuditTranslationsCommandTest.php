<?php

declare(strict_types=1);

use App\Console\Commands\AuditTranslationsCommand;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Lang;

mutates(AuditTranslationsCommand::class);

it('reports untranslated source and catalog keys without using the fallback locale', function (): void {
    $path             = '.tmp/translation-audit-'.bin2hex(random_bytes(8));
    $root             = base_path($path);
    $originalLangPath = lang_path();
    File::ensureDirectoryExists($root.'/lang/en');
    File::ensureDirectoryExists($root.'/lang/fa');

    try {
        app()->useLangPath($root.'/lang');
        Lang::addPath(lang_path());
        config()->set('app.fallback_locale', 'en');
        File::put(lang_path('en/audit_fixture.php'), "<?php return ['only_english' => 'English', 'blank' => 'Filled'];");
        File::put(lang_path('fa/audit_fixture.php'), "<?php return ['blank' => '  '];");
        File::put(lang_path('en.json'), '{"Catalog only":"Catalog only"}');
        File::put($root.'/example.php', <<<'PHP'
            <?php
            // __('audit_fixture.commented');
            __(locale: 'fa', key: 'audit_fixture.'.'only_english');
            __($dynamic);
            PHP);
        File::put($root.'/example.blade.php', "@lang('audit_fixture.missing_everywhere')");

        $this->artisan('translations:audit', ['--path' => [$path], '--locale' => ['fa'], '--show-dynamic' => true])
            ->expectsOutputToContain('Dynamic key: '.$path.'/example.php:4')
            ->expectsOutputToContain('audit_fixture.only_english')
            ->expectsOutputToContain('audit_fixture.blank')
            ->expectsOutputToContain('audit_fixture.missing_everywhere')
            ->expectsOutputToContain('Catalog only')
            ->doesntExpectOutputToContain('audit_fixture.commented')
            ->assertFailed();

        File::put(lang_path('fa/audit_fixture.php'), "<?php return ['only_english' => 'Translated', 'blank' => 'Filled', 'missing_everywhere' => 'Present'];");
        File::put(lang_path('fa.json'), '{"Catalog only":"Translated"}');

        $this->artisan('translations:audit', ['--path' => [$path], '--locale' => ['fa']])
            ->expectsOutput('No missing translations found.')
            ->assertSuccessful();
    } finally {
        app()->useLangPath($originalLangPath);
        File::deleteDirectory($root);
    }
});
