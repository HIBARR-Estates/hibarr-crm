<?php

namespace Tests\Feature\WhatsNew;

use Illuminate\Support\Facades\File;

/**
 * make:whats-new writes a migration and TODO copy in all four locales. Runs
 * against copies in a temp folder so the real lang files and migrations are
 * never touched.
 */
class MakeWhatsNewCommandTest extends WhatsNewTestCase
{
    private string $sandbox;

    private string $originalLangPath;

    private string $originalDatabasePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalLangPath = $this->app->langPath();
        $this->originalDatabasePath = $this->app->databasePath();

        $this->sandbox = sys_get_temp_dir().'/whats-new-command-'.uniqid();
        File::ensureDirectoryExists($this->sandbox.'/database/migrations');

        foreach (['eng', 'de', 'tr', 'ru'] as $locale) {
            File::ensureDirectoryExists($this->sandbox."/lang/{$locale}");
            File::copy(lang_path("{$locale}/whats_new.php"), $this->sandbox."/lang/{$locale}/whats_new.php");
        }

        $this->app->useLangPath($this->sandbox.'/lang');
        $this->app->useDatabasePath($this->sandbox.'/database');
    }

    protected function tearDown(): void
    {
        $this->app->useLangPath($this->originalLangPath);
        $this->app->useDatabasePath($this->originalDatabasePath);
        File::deleteDirectory($this->sandbox);

        parent::tearDown();
    }

    public function test_it_writes_a_migration_and_todo_copy_in_every_locale(): void
    {
        $this->artisan('make:whats-new', [
            'slug' => 'calls-page',
            '--category' => 'calls',
            '--tour' => 'deals-list-v1',
            '--flag' => 'crm.softphone',
            '--nav' => 'calls',
            '--badge-until' => '2026-12-31',
            '--steps' => 2,
        ])->assertExitCode(0);

        $migrations = glob($this->sandbox.'/database/migrations/*_announce_calls_page.php');
        $this->assertCount(1, $migrations);

        $source = file_get_contents($migrations[0]);
        $this->assertStringContainsString("FeatureAnnouncements::upsert([", $source);
        $this->assertStringContainsString("'nav_badge_until' => '2026-12-31'", $source);
        $this->assertStringContainsString("FeatureAnnouncements::remove('calls-page')", $source);

        foreach (['eng', 'de', 'tr', 'ru'] as $locale) {
            $lang = require $this->sandbox."/lang/{$locale}/whats_new.php";
            $entry = $lang['entries']['calls-page'] ?? null;

            $this->assertNotNull($entry, "{$locale} has no stub.");
            $this->assertStringStartsWith('TODO', $entry['title']);
            $this->assertCount(2, $entry['guide']);
            // Existing entries are untouched.
            $this->assertArrayHasKey('whats-new', $lang['entries']);
        }
    }

    public function test_the_generated_migration_runs(): void
    {
        $this->artisan('make:whats-new', ['slug' => 'calls-page', '--category' => 'calls'])->assertExitCode(0);

        $migration = require glob($this->sandbox.'/database/migrations/*_announce_calls_page.php')[0];
        $migration->up();

        $this->assertDatabaseHas('feature_announcements', ['slug' => 'calls-page', 'category' => 'calls']);

        $migration->down();
        $this->assertDatabaseMissing('feature_announcements', ['slug' => 'calls-page']);
    }

    public function test_it_refuses_an_invalid_entry_and_writes_nothing(): void
    {
        $this->artisan('make:whats-new', ['slug' => 'calls-page', '--tour' => 'no-such-tour-v1'])->assertExitCode(1);

        $this->assertSame([], glob($this->sandbox.'/database/migrations/*.php'));
        $lang = require $this->sandbox.'/lang/eng/whats_new.php';
        $this->assertArrayNotHasKey('calls-page', $lang['entries']);
    }

    public function test_running_twice_does_not_duplicate_the_copy(): void
    {
        $this->artisan('make:whats-new', ['slug' => 'calls-page'])->assertExitCode(0);
        $this->artisan('make:whats-new', ['slug' => 'calls-page'])->assertExitCode(0);

        $source = file_get_contents($this->sandbox.'/lang/eng/whats_new.php');
        $this->assertSame(1, substr_count($source, "'calls-page' => ["));
    }

    public function test_it_warns_when_a_nav_badge_has_no_end_date(): void
    {
        $this->artisan('make:whats-new', ['slug' => 'calls-page', '--nav' => 'calls'])
            ->expectsOutputToContain('Confirm the date with the developer')
            ->assertExitCode(0);
    }
}
