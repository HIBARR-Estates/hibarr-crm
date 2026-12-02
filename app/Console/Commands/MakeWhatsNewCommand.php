<?php

namespace App\Console\Commands;

use App\Support\WhatsNew\FeatureAnnouncements;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Scaffolds a What's New entry: a migration that calls FeatureAnnouncements::upsert()
 * and TODO copy under entries.<slug> in resources/lang/{eng,de,tr,ru}/whats_new.php.
 * The TODO copy fails WhatsNewLangTest until it is written, so it cannot ship blank.
 *
 *   php artisan make:whats-new calls-page --category=calls --tour=calls-page-v1 \
 *       --flag=crm.softphone --nav=calls --badge-until=2026-12-31 --steps=3
 */
class MakeWhatsNewCommand extends Command
{
    protected $signature = 'make:whats-new
        {slug : lower-case-hyphenated id, e.g. calls-page}
        {--category=general : area of the CRM (config/whats-new.php categories)}
        {--kind=new : new | improved}
        {--tour= : tourId from tour-registry.json to link}
        {--url= : relative "Go to feature" link when there is no tour}
        {--flag= : feature flag the feature is behind}
        {--permission= : permission the user must hold (any level)}
        {--audience=staff : staff | partner | all}
        {--nav= : sidebar item key that gets a "New" badge}
        {--badge-until= : last day of the nav badge (YYYY-MM-DD); ask the developer}
        {--new-days= : days the entry counts as new (default config whats-new.new_for_days)}
        {--published= : release date/time; omit to use when the migration runs}
        {--steps=3 : number of how-to steps in the guide}
        {--highlight : show as the large card at the top}';

    protected $description = "Scaffold a What's New entry (migration + lang stubs in every locale)";

    private const LOCALES = ['eng', 'de', 'tr', 'ru'];

    public function handle(): int
    {
        foreach (['new-days', 'steps'] as $option) {
            $value = $this->option($option);
            if ($value !== null && ! preg_match('/^\d+$/', (string) $value)) {
                $this->error("--{$option} must be a whole number of days or steps, got '{$value}'.");

                return self::FAILURE;
            }
        }

        $attributes = array_filter([
            'slug' => (string) $this->argument('slug'),
            'category' => $this->option('category'),
            'kind' => $this->option('kind'),
            'tour_id' => $this->option('tour'),
            'target_url' => $this->option('url'),
            'feature_flag' => $this->option('flag'),
            'permission' => $this->option('permission'),
            'audience' => $this->option('audience'),
            'nav_key' => $this->option('nav'),
            'nav_badge_until' => $this->option('badge-until'),
            'new_for_days' => $this->option('new-days') !== null ? (int) $this->option('new-days') : null,
            'published_at' => $this->option('published'),
            'guide_steps' => (int) $this->option('steps'),
            'is_highlighted' => (bool) $this->option('highlight'),
        ], fn ($value) => $value !== null && $value !== '' && $value !== false);

        try {
            FeatureAnnouncements::normalize($attributes);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if (isset($attributes['nav_key']) && ! isset($attributes['nav_badge_until'])) {
            $days = (int) config('whats-new.nav_badge_days', 14);
            $this->warn("No --badge-until given: the nav badge will end {$days} days after release (config whats-new.nav_badge_days). Confirm the date with the developer.");
        }

        // A slug that already has copy is an update: its rollback must not delete the entry.
        $isUpdate = $this->slugExists($attributes['slug']);
        if ($isUpdate) {
            $this->warn("'{$attributes['slug']}' already exists: writing an update migration. Its down() leaves the entry in place.");
        }

        $migration = $this->writeMigration($attributes, $isUpdate);
        $this->info("Created {$migration}");

        foreach (self::LOCALES as $locale) {
            $result = $this->writeLangStub($locale, $attributes['slug'], (int) ($attributes['guide_steps'] ?? 0));
            $this->line("resources/lang/{$locale}/whats_new.php: {$result}");
        }

        $this->newLine();
        $this->line('Next: replace every TODO in the lang files (all four locales), bump I18N_DICT_VERSION');
        $this->line('in resources/js/lib/i18n.ts, and register any new tour in tour-registry.json.');

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function writeMigration(array $attributes, bool $isUpdate): string
    {
        $base = now()->format('Y_m_d_His').'_'.($isUpdate ? 'update' : 'announce').'_'.Str::snake(str_replace('-', '_', $attributes['slug']));
        $name = $base.'.php';
        // Never overwrite a migration (two runs in the same second).
        for ($i = 2; file_exists(database_path('migrations/'.$name)); $i++) {
            $name = $base.'_'.$i.'.php';
        }
        $path = database_path('migrations/'.$name);

        $lines = [];
        foreach ($attributes as $key => $value) {
            $lines[] = '            '.var_export($key, true).' => '.var_export($value, true).',';
        }
        $body = implode("\n", $lines);
        $slug = var_export($attributes['slug'], true);
        $down = $isUpdate
            ? "        // Update of an existing entry: rolling back leaves it in place (deleting it would\n        // also delete every user's interactions). Restore earlier values with a new migration if needed."
            : "        FeatureAnnouncements::remove({$slug});";

        file_put_contents($path, <<<PHP
<?php

use App\\Support\\WhatsNew\\FeatureAnnouncements;
use Illuminate\\Database\\Migrations\\Migration;

/**
 * What's New entry. Copy: whats_new.entries.{$attributes['slug']}.* in resources/lang/{eng,de,tr,ru}/whats_new.php.
 */
return new class extends Migration
{
    public function up(): void
    {
        FeatureAnnouncements::upsert([
{$body}
        ]);
    }

    public function down(): void
    {
{$down}
    }
};

PHP);

        return 'database/migrations/'.$name;
    }

    private function slugExists(string $slug): bool
    {
        $path = lang_path('eng/whats_new.php');
        if (is_file($path) && isset((require $path)['entries'][$slug])) {
            return true;
        }

        try {
            return \App\Models\FeatureAnnouncement::where('slug', $slug)->exists();
        } catch (\Throwable) {
            return false; // no database (e.g. tables not migrated yet)
        }
    }

    /**
     * Appends TODO copy for the slug to the end of the entries array. Relies on
     * entries being the last key in the file (as the files say).
     */
    private function writeLangStub(string $locale, string $slug, int $steps): string
    {
        $path = lang_path($locale.'/whats_new.php');

        if (! is_file($path)) {
            return 'missing file, skipped';
        }

        $existing = require $path;
        if (isset($existing['entries'][$slug])) {
            return 'entry already exists, left as is';
        }

        $guide = '';
        for ($i = 1; $i <= $steps; $i++) {
            $guide .= "                '{$i}' => 'TODO: step {$i}',\n";
        }

        $stub = "        '{$slug}' => [\n"
            ."            'title' => 'TODO: title',\n"
            ."            'summary' => 'TODO: one line shown on the card',\n"
            ."            'body' => 'TODO: what it is and why it helps',\n"
            .($steps > 0 ? "            'guide' => [\n{$guide}            ],\n" : '')
            ."        ],\n";

        $contents = (string) file_get_contents($path);
        $closing = "    ],\n];";
        $position = strrpos($contents, $closing);

        if ($position === false) {
            return 'could not find the end of entries; add the keys by hand';
        }

        file_put_contents($path, substr($contents, 0, $position).$stub.substr($contents, $position));

        return 'added TODO copy';
    }
}
