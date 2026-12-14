<?php

namespace Tests\Unit\Automation;

use App\Http\Controllers\DealAutomationController;
use App\Services\AutomationFieldCatalog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Saving an automation with a "Meta conversion" step failed with no usable
 * reason: the builder keeps every field a step has ever had (a new step starts
 * with assign_strategy = specific_user and no user), so a cross-field rule such
 * as `assign_user_id required_if assign_strategy,specific_user` fired on a step
 * that has nothing to do with assigning, and the 422 only said "The given data
 * was invalid.". These tests pin the two fixes: an action keeps only the fields
 * its type owns, and every rejection names its step.
 */
class AutomationActionValidationTest extends TestCase
{
    public function test_meta_conversion_step_drops_leftover_assign_fields(): void
    {
        $normalized = AutomationFieldCatalog::normalizeAction([
            'action_type' => 'meta_conversion',
            'meta_event_name' => 'Purchase',
            'meta_event_value' => 99.5,
            'meta_event_value_source' => 'deal_value',
            // What a freshly added builder step carries:
            'assign_strategy' => 'specific_user',
            'assign_user_id' => null,
            'assign_pool_id' => null,
            'assign_when_owned' => 'skip',
            'assignee_type' => 'specific_user',
            'assignee_user_id' => null,
            'recipient_types' => ['client'],
            'due_time' => '9am',
        ]);

        $this->assertSame([
            'action_type' => 'meta_conversion',
            'meta_event_name' => 'Purchase',
            'meta_event_value' => 99.5,
            'meta_event_value_source' => 'deal_value',
        ], $normalized);
    }

    public function test_every_action_type_keeps_only_its_own_fields(): void
    {
        $everything = array_fill_keys(
            array_unique(array_merge(...array_values(AutomationFieldCatalog::ACTION_FIELDS))),
            'x'
        );

        foreach (AutomationFieldCatalog::ACTION_FIELDS as $type => $owned) {
            $normalized = AutomationFieldCatalog::normalizeAction(['action_type' => $type] + $everything);

            $this->assertEqualsCanonicalizing(
                array_merge(['action_type'], $owned),
                array_keys($normalized),
                "{$type} must keep exactly its own fields"
            );
        }
    }

    public function test_every_action_type_the_builder_offers_has_a_field_map(): void
    {
        $types = array_unique(array_merge(
            AutomationFieldCatalog::DEAL_ACTION_TYPES,
            AutomationFieldCatalog::LEAD_ACTION_TYPES
        ));

        foreach ($types as $type) {
            $this->assertArrayHasKey($type, AutomationFieldCatalog::ACTION_FIELDS, "{$type} has no entry in ACTION_FIELDS");
        }
    }

    public function test_a_nova_message_step_keeps_its_content_and_recipients_through_save_validation(): void
    {
        session(['company' => (object) ['id' => 1]]);

        $request = Request::create('/deal-automations', 'POST', [
            'name' => 'Nova alert',
            'subject_type' => 'lead',
            'priority' => 0,
            'actions' => [[
                'action_type' => 'send_nova_message',
                'title' => 'New lead',
                'content' => 'Call {{client_name}} today.',
                'recipient_types' => ['lead_owner', 'custom_email'],
                'recipient_user_ids' => [],
                'recipient_emails' => 'team@hibarr.de',
                // Leftovers from another step type must not survive:
                'assign_strategy' => 'specific_user',
                'email_template_id' => 999,
            ]],
        ]);

        $method = new ReflectionMethod(DealAutomationController::class, 'validateAutomationRequest');
        $method->setAccessible(true);
        $method->invoke(new DealAutomationController, $request, 'lead');

        $action = $request->input('actions.0');
        $this->assertSame('Call {{client_name}} today.', $action['content']);
        $this->assertSame('New lead', $action['title']);
        $this->assertSame(['lead_owner', 'custom_email'], $action['recipient_types']);
        $this->assertSame('team@hibarr.de', $action['recipient_emails']);
        $this->assertArrayNotHasKey('assign_strategy', $action);
        $this->assertArrayNotHasKey('email_template_id', $action);
    }

    public function test_unknown_action_type_keeps_only_its_type(): void
    {
        $this->assertSame(
            ['action_type' => 'bogus'],
            AutomationFieldCatalog::normalizeAction(['action_type' => 'bogus', 'title' => 'x'])
        );
    }

    public function test_lead_settable_fields_never_show_ids_in_their_labels(): void
    {
        foreach (AutomationFieldCatalog::LEAD_SETTABLE_FIELDS as $field => $label) {
            $this->assertStringNotContainsStringIgnoringCase('id)', $label, "{$field} label exposes an id");
            $this->assertStringNotContainsString('(ID', $label);
        }

        $this->assertGreaterThan(4, count(AutomationFieldCatalog::LEAD_SETTABLE_FIELDS));
    }

    public function test_lead_lookup_and_enum_fields_are_all_settable_fields(): void
    {
        $settable = array_keys(AutomationFieldCatalog::LEAD_SETTABLE_FIELDS);

        foreach (array_keys(AutomationFieldCatalog::LEAD_SETTABLE_LOOKUPS) as $field) {
            $this->assertContains($field, $settable);
        }
        foreach (array_keys(AutomationFieldCatalog::leadSettableEnumOptions()) as $field) {
            $this->assertContains($field, $settable);
        }
    }

    public function test_lead_categories_can_be_set_or_added_as_a_multi_value_field(): void
    {
        foreach (['lead_categories', 'lead_categories_add'] as $field) {
            $this->assertArrayHasKey($field, AutomationFieldCatalog::LEAD_SETTABLE_FIELDS);
            $this->assertArrayHasKey($field, AutomationFieldCatalog::LEAD_SETTABLE_MULTI_LOOKUPS);
        }
    }

    public function test_parse_id_list_reads_a_comma_separated_value(): void
    {
        $this->assertSame([3, 7], AutomationFieldCatalog::parseIdList('3, 7,3'));
        $this->assertSame([5], AutomationFieldCatalog::parseIdList(5));
        $this->assertSame([2, 9], AutomationFieldCatalog::parseIdList(['2', 9]));
        $this->assertSame([], AutomationFieldCatalog::parseIdList('a,,0,-1'));
        $this->assertSame([], AutomationFieldCatalog::parseIdList(null));
    }

    public function test_lead_set_field_rejects_a_category_list_with_no_valid_ids(): void
    {
        $errors = $this->leadSetFieldErrors([
            ['action_type' => 'set_field_value', 'field_name' => 'lead_categories_add', 'field_value' => 'abc'],
        ]);

        $this->assertArrayHasKey('actions.0.field_value', $errors);
        $this->assertStringContainsString('Step 1', $errors['actions.0.field_value'][0]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $actions
     * @return array<string, array<int, string>>
     */
    private function leadSetFieldErrors(array $actions): array
    {
        $validator = Validator::make([], []);
        $method = new ReflectionMethod(DealAutomationController::class, 'validateLeadSetFieldActions');
        $method->setAccessible(true);
        $method->invoke(new DealAutomationController, $validator, $actions);

        return $validator->errors()->messages();
    }

    public function test_lead_set_field_accepts_a_valid_enum_value(): void
    {
        $this->assertSame([], $this->leadSetFieldErrors([
            ['action_type' => 'set_field_value', 'field_name' => 'temperature', 'field_value' => 'hot'],
            ['action_type' => 'set_field_value', 'field_name' => 'salutation', 'field_value' => 'frau'],
            ['action_type' => 'set_field_value', 'field_name' => 'occupation', 'field_value' => 'Architect'],
        ]));
    }

    public function test_lead_set_field_rejects_a_field_that_is_not_settable(): void
    {
        $errors = $this->leadSetFieldErrors([
            ['action_type' => 'set_field_value', 'field_name' => 'client_email', 'field_value' => 'a@b.c'],
        ]);

        $this->assertArrayHasKey('actions.0.field_name', $errors);
        $this->assertStringContainsString('Step 1', $errors['actions.0.field_name'][0]);
    }

    public function test_lead_set_field_rejects_an_invalid_enum_value_and_names_the_step(): void
    {
        $errors = $this->leadSetFieldErrors([
            ['action_type' => 'wait', 'wait_duration_value' => 5],
            ['action_type' => 'set_field_value', 'field_name' => 'temperature', 'field_value' => 'scorching'],
        ]);

        $this->assertArrayHasKey('actions.1.field_value', $errors);
        $this->assertStringContainsString('Step 2', $errors['actions.1.field_value'][0]);
    }

    public function test_other_action_types_are_ignored_by_the_lead_set_field_check(): void
    {
        $this->assertSame([], $this->leadSetFieldErrors([
            ['action_type' => 'meta_conversion', 'field_name' => 'nonsense', 'field_value' => 'nonsense'],
        ]));
    }

    public function test_automation_validation_messages_exist_in_every_language(): void
    {
        $english = include base_path('resources/lang/eng/validation.php');
        $this->assertArrayHasKey('automation', $english);

        $keys = fn (array $a) => array_keys($a);

        foreach (['de', 'tr', 'ru'] as $lang) {
            $translated = include base_path("resources/lang/{$lang}/validation.php");

            $this->assertArrayHasKey('automation', $translated, $lang);
            $this->assertEqualsCanonicalizing($keys($english['automation']), $keys($translated['automation']), "{$lang}: validation.automation keys");
            $this->assertEqualsCanonicalizing(
                $keys($english['automation']['attributes']),
                $keys($translated['automation']['attributes']),
                "{$lang}: validation.automation.attributes keys"
            );

            // The step number has to survive translation.
            foreach (['meta_event_name_required', 'field_value_required', 'recipients_required'] as $key) {
                $this->assertStringContainsString(':position', $translated['automation'][$key], "{$lang}.{$key}");
            }
        }
    }

    public function test_every_message_the_controller_asks_for_is_defined(): void
    {
        $controller = new DealAutomationController;
        $method = new ReflectionMethod($controller, 'validationMessages');
        $method->setAccessible(true);

        // __() hands back the key itself when a translation is missing.
        foreach ($method->invoke($controller) as $rule => $message) {
            $this->assertStringNotStartsWith('validation.automation.', (string) $message, "{$rule} points at a missing validation.automation message");
            $this->assertNotSame('', trim((string) $message), $rule);
        }
    }
}
