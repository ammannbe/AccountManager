<?php

namespace Tests\Feature;

use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

class GermanTranslationsTest extends TestCase
{
    /**
     * Words that are the same in both languages.
     *
     * @var list<string>
     */
    private const SAME_IN_GERMAN = [
        'Admin', 'Audio: :language', 'Downloads', 'Remuxing', 'Name', 'Passkeys', 'PDF', 'Plan', 'Position', 'Secret', 'Status',
        'Total', 'URL', 'Version', 'Webhook', 'Webhooks', 'Banner', 'Information', 'Link (URL)', 'Text', 'Person',
        'Moderator: :level', 'Moderator', 'System', 'Details', 'Avatar: :source', 'Avatar',
    ];

    /**
     * @return array<string, string>
     */
    private function german(): array
    {
        /** @var array<string, string> $translations */
        $translations = json_decode((string) file_get_contents(lang_path('de.json')), true);

        return $translations;
    }

    /**
     * @param  array<string, mixed>  $lines
     * @return array<string, string>
     */
    private function dot(array $lines, string $prefix = ''): array
    {
        $flat = [];

        foreach ($lines as $key => $value) {
            is_array($value)
                ? $flat += $this->dot($value, $prefix.$key.'.')
                : $flat[$prefix.$key] = (string) $value;
        }

        return $flat;
    }

    public function test_validation_messages_are_german_and_read_correctly_for_any_field_name(): void
    {
        app()->setLocale('de');

        $errors = Validator::make(['x' => '', 'tags' => 'x'], ['x' => 'required', 'tags' => 'array'], [], ['x' => 'Zugangsgruppen', 'tags' => 'Schlagwort'])->errors();

        $this->assertSame('Das Feld Zugangsgruppen muss ausgefüllt werden.', $errors->first('x'));
        $this->assertSame('Das Feld Schlagwort muss eine Liste sein.', $errors->first('tags'));
    }

    public function test_a_regional_german_locale_uses_the_german_validation_messages(): void
    {
        app()->setLocale('de_CH');

        $this->assertSame('de', app()->getLocale());
        $this->assertSame('Das Feld name muss ausgefüllt werden.', Validator::make(['name' => ''], ['name' => 'required'])->errors()->first('name'));
    }

    public function test_labels_derived_from_a_name_are_translated_and_keep_their_capitalisation(): void
    {
        app()->setLocale('de');

        $this->assertSame('Erstellt am', TextEntry::make('created_at')->getLabel());
        $this->assertSame('Versuche', TextColumn::make('attempts')->getLabel());
        $this->assertSame('Meldung', TextColumn::make('message')->getLabel());
        $this->assertSame('Aktion', TextColumn::make('action')->getLabel());
        $this->assertSame('Name', TextInput::make('name')->getValidationAttribute());
    }

    public function test_every_german_text_has_a_translation_with_the_same_placeholders(): void
    {
        foreach ($this->german() as $english => $german) {
            if (! in_array($english, self::SAME_IN_GERMAN, true)) {
                $this->assertNotSame($english, $german, "Not translated: {$english}");
            }

            preg_match_all('/:[A-Za-z_]+/', $english, $expected);
            preg_match_all('/:[A-Za-z_]+/', $german, $actual);

            $this->assertEqualsCanonicalizing($expected[0], $actual[0], "Placeholders differ: {$english}");
        }
    }

    public function test_german_texts_use_swiss_quotes_and_the_agreed_terms(): void
    {
        foreach ($this->german() as $english => $german) {
            $this->assertStringNotContainsString('"', $german, "Use «…» instead of \"…\": {$english}");
            $this->assertStringNotContainsString('ß', $german, "Swiss spelling: {$english}");
            $this->assertDoesNotMatchRegularExpression('/\bUser|-User|Usern\b/', $german, "Use \"Benutzer\": {$english}");
        }
    }

    public function test_the_german_files_define_every_key_of_the_framework(): void
    {
        foreach (['validation', 'auth', 'passwords', 'pagination'] as $file) {
            $framework = require base_path("vendor/laravel/framework/src/Illuminate/Translation/lang/en/{$file}.php");
            $german = require lang_path("de/{$file}.php");

            // "custom" and "attributes" are empty hooks for the app, the framework only shows an example.
            $keys = fn (array $lines): array => array_keys(Arr::dot(Arr::except($lines, ['custom', 'attributes'])));

            $this->assertEqualsCanonicalizing($keys($framework), $keys($german), "lang/de/{$file}.php");
        }

        foreach (glob(lang_path('de/*.php')) ?: [] as $file) {
            $this->assertStringNotContainsString('ß', (string) file_get_contents($file), basename($file));
        }
    }

    public function test_the_filament_overrides_address_the_reader_informally_and_still_match_filament(): void
    {
        $packages = [
            'filament-panels' => 'filament', 'filament-forms' => 'forms', 'filament-tables' => 'tables',
            'filament-actions' => 'actions', 'filament-notifications' => 'notifications',
        ];
        $checked = 0;

        foreach ($packages as $namespace => $package) {
            $directory = lang_path("vendor/{$namespace}/de");
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS));

            foreach ($files as $file) {
                $relative = substr((string) $file->getPathname(), strlen($directory) + 1);
                $original = base_path("vendor/filament/{$package}/resources/lang/en/{$relative}");

                $this->assertFileExists($original, "Filament no longer has {$namespace}::{$relative}");

                /** @var array<string, mixed> $overrides */
                $overrides = require $file->getPathname();
                /** @var array<string, mixed> $english */
                $english = require $original;

                foreach ($this->dot($overrides) as $key => $text) {
                    $this->assertArrayHasKey($key, $this->dot($english), "{$namespace}::{$relative} no longer has {$key}");
                    $this->assertDoesNotMatchRegularExpression('/\b(Sie|Ihr|Ihre|Ihren|Ihrem|Ihnen|Ihrer)\b/', $text, "{$namespace}::{$relative} {$key}");
                    $checked++;
                }
            }
        }

        $this->assertGreaterThan(20, $checked);
    }

    public function test_the_overrides_are_in_use(): void
    {
        app()->setLocale('de');

        $this->assertSame('Bist du sicher, dass du das tun möchtest?', __('filament-actions::modal.confirmation'));
        $this->assertSame('Melde dich an.', __('filament-panels::auth/pages/login.heading'));
        $this->assertSame('Bitte wählen', __('filament-forms::components.select.placeholder'));
    }
}
