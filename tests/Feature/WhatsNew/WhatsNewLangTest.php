<?php

namespace Tests\Feature\WhatsNew;

use App\Models\FeatureAnnouncement;

/**
 * Every What's New entry has its copy, in every locale, and none of it is the
 * TODO text make:whats-new writes — so an entry cannot ship blank or English-only.
 */
class WhatsNewLangTest extends WhatsNewTestCase
{
    private const LOCALES = ['eng', 'de', 'tr', 'ru'];

    public function test_every_entry_has_title_summary_body_and_its_guide_steps_in_every_locale(): void
    {
        $entries = FeatureAnnouncement::all();
        $this->assertNotEmpty($entries, 'The backfill migration should have created entries.');

        foreach (self::LOCALES as $locale) {
            $copy = $this->lang($locale)['entries'] ?? [];

            foreach ($entries as $entry) {
                $prefix = "{$locale}: whats_new.entries.{$entry->slug}";
                $this->assertArrayHasKey($entry->slug, $copy, "{$prefix} is missing.");

                foreach (['title', 'summary', 'body'] as $field) {
                    $this->assertNotEmpty($copy[$entry->slug][$field] ?? null, "{$prefix}.{$field} is missing.");
                }

                for ($step = 1; $step <= $entry->guide_steps; $step++) {
                    $this->assertNotEmpty(
                        $copy[$entry->slug]['guide'][(string) $step] ?? null,
                        "{$prefix}.guide.{$step} is missing (guide_steps is {$entry->guide_steps}).",
                    );
                }
            }
        }
    }

    public function test_no_copy_is_left_as_a_todo(): void
    {
        foreach (self::LOCALES as $locale) {
            $lang = $this->lang($locale);
            array_walk_recursive($lang, function ($value, $key) use ($locale) {
                $this->assertStringStartsNotWith('TODO', (string) $value, "{$locale}/whats_new.php still has TODO copy ({$key}).");
            });
        }
    }

    public function test_every_locale_has_the_same_keys_as_english(): void
    {
        $english = $this->flatKeys($this->lang('eng'));

        foreach (['de', 'tr', 'ru'] as $locale) {
            $keys = $this->flatKeys($this->lang($locale));
            $this->assertSame([], array_values(array_diff($english, $keys)), "{$locale}/whats_new.php is missing keys.");
            $this->assertSame([], array_values(array_diff($keys, $english)), "{$locale}/whats_new.php has keys English does not.");
        }
    }

    public function test_every_category_has_a_label(): void
    {
        foreach (self::LOCALES as $locale) {
            $labels = $this->lang($locale)['categories'] ?? [];

            foreach (config('whats-new.categories') as $category) {
                $this->assertNotEmpty($labels[$category] ?? null, "{$locale}: whats_new.categories.{$category} is missing.");
            }
        }
    }

    public function test_the_lang_file_is_served_to_the_frontend(): void
    {
        $translations = app(\App\Services\I18nTranslationService::class)->getTranslations('en');

        $this->assertArrayHasKey('whats_new.menu.label', $translations);
        $this->assertArrayHasKey('whats_new.entries.whats-new.title', $translations);
    }

    /**
     * @return array<string, mixed>
     */
    private function lang(string $locale): array
    {
        return require lang_path("{$locale}/whats_new.php");
    }

    /**
     * @param  array<string, mixed>  $array
     * @return array<int, string>
     */
    private function flatKeys(array $array, string $prefix = ''): array
    {
        $keys = [];

        foreach ($array as $key => $value) {
            $path = $prefix === '' ? (string) $key : "{$prefix}.{$key}";
            $keys = is_array($value) ? array_merge($keys, $this->flatKeys($value, $path)) : array_merge($keys, [$path]);
        }

        return $keys;
    }
}
