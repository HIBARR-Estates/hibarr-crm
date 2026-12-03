<?php

namespace Tests\Feature\FinancialAssessment;

use Tests\TestCase;

/**
 * The What's New entry for financial assessments is complete and correctly gated: its copy exists in every
 * locale with every guide step, and the flag and permission it names are real. (File-level checks, so it
 * needs no database; WhatsNewLangTest covers the same copy rules for entries that migrations create.)
 */
class WhatsNewEntryTest extends TestCase
{
    private const SLUG = 'lead-financial-assessments';

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    public function test_the_entry_names_a_real_flag_and_permission_and_a_valid_category(): void
    {
        $migration = file_get_contents($this->root().'/database/migrations/2026_12_03_100100_announce_lead_financial_assessments.php');
        $features = require $this->root().'/config/features.php';
        $whatsNew = require $this->root().'/config/whats-new.php';

        $this->assertStringContainsString("'feature_flag' => 'crm.lead-financial-assessments'", $migration);
        $this->assertContains('crm.lead-financial-assessments', $features['known_flags']);
        $this->assertStringContainsString("'permission' => 'view_lead_financials'", $migration);
        $this->assertStringContainsString("'name' => 'view_lead_financials'", file_get_contents($this->root().'/app/Models/Module.php'));
        $this->assertStringContainsString("'category' => 'leads'", $migration);
        $this->assertContains('leads', $whatsNew['categories']);
    }

    public function test_every_locale_has_the_copy_and_all_six_guide_steps_with_no_todo(): void
    {
        foreach (['eng', 'de', 'tr', 'ru'] as $locale) {
            $copy = (require $this->root()."/resources/lang/{$locale}/whats_new.php")['entries'][self::SLUG] ?? null;

            $this->assertNotNull($copy, "{$locale}: entry missing");
            foreach (['title', 'summary', 'body'] as $field) {
                $this->assertNotEmpty($copy[$field] ?? null, "{$locale}: {$field}");
                $this->assertStringStartsNotWith('TODO', $copy[$field]);
            }
            $this->assertSame(['1', '2', '3', '4', '5', '6'], array_map('strval', array_keys($copy['guide'])), "{$locale}: guide steps");
        }

        // The migration's guide_steps must match the copy.
        $this->assertStringContainsString("'guide_steps' => 6", file_get_contents($this->root().'/database/migrations/2026_12_03_100100_announce_lead_financial_assessments.php'));
    }

    public function test_the_guide_names_the_real_buttons_in_english(): void
    {
        $guide = implode(' ', (require $this->root().'/resources/lang/eng/whats_new.php')['entries'][self::SLUG]['guide']);
        $labels = (require $this->root().'/resources/lang/eng/pages.php')['leads']['financials'];

        foreach ([
            'Financials' => 'Financials',
            $labels['empty']['start'] => 'start',
            $labels['update'] => 'update',
            $labels['drawer']['add_line'] => 'add line',
            $labels['drawer']['review'] => 'review',
            $labels['review']['verify'] => 'verify',
        ] as $label => $what) {
            $this->assertStringContainsString($label, $guide, "guide should name the {$what} control as \"{$label}\"");
        }
    }
}
