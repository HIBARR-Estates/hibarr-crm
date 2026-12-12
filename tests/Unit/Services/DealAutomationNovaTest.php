<?php

namespace Tests\Unit\Services;

use App\Models\Deal;
use App\Models\DealAutomation;
use App\Models\DealAutomationAction;
use App\Models\DealAutomationLog;
use App\Models\Lead;
use App\Models\LeadAgent;
use App\Models\User;
use App\Services\AutomationFieldCatalog;
use App\Services\ConditionEvaluatorService;
use App\Services\DealAutomationService;
use App\Services\FieldResolverService;
use App\Services\Notifications\MailDeliveryRecorder;
use App\Support\AutomationV2Feature;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Mockery;
use ReflectionMethod;
use Tests\Concerns\SetsFeatureFlags;
use Tests\TestCase;

class DealAutomationNovaTest extends TestCase
{
    use SetsFeatureFlags;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setFeatureFlag(AutomationV2Feature::FLAG, true);

        Config::set('services.notification_service.base_url', 'https://uns.test');
        Config::set('services.notification_service.internal_api_key', 'test-key');
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $fieldValues
     * @return array{service: DealAutomationService, logs: \ArrayObject<int, array<string, mixed>>}
     */
    private function makeService(array $fieldValues = []): array
    {
        $fieldResolver = Mockery::mock(FieldResolverService::class);
        $fieldResolver->shouldReceive('resolve')
            ->andReturnUsing(fn ($subject, string $key) => $fieldValues[$key] ?? null);

        $conditionEvaluator = Mockery::mock(ConditionEvaluatorService::class);
        $mailDeliveryRecorder = new MailDeliveryRecorder;

        $logs = new \ArrayObject;

        $service = Mockery::mock(DealAutomationService::class, [
            $fieldResolver,
            $conditionEvaluator,
            $mailDeliveryRecorder,
        ])->makePartial();
        $service->shouldAllowMockingProtectedMethods();

        $service->shouldReceive('logAction')
            ->andReturnUsing(function ($subject, $automation, string $description, string $status = DealAutomationLog::STATUS_SUCCESS, ?string $channel = null, ?array $details = null) use ($logs) {
                $logs->append([
                    'description' => $description,
                    'status' => $status,
                    'channel' => $channel,
                    'details' => $details,
                ]);
            });

        $service->shouldReceive('recordAutomationOutcomeEvent')->zeroOrMoreTimes();

        return ['service' => $service, 'logs' => $logs];
    }

    private function invokePerformAction(DealAutomationService $service, Deal|Lead $subject, DealAutomationAction $action, DealAutomation $automation): void
    {
        $method = new ReflectionMethod($service, 'performAction');
        $method->setAccessible(true);
        $method->invoke($service, $subject, $action, $automation);
    }

    public function test_catalog_exposes_send_nova_message_for_deals_and_leads(): void
    {
        $this->assertContains('send_nova_message', AutomationFieldCatalog::DEAL_ACTION_TYPES);
        $this->assertContains('send_nova_message', AutomationFieldCatalog::LEAD_ACTION_TYPES);

        $this->assertArrayHasKey('deal_agent', AutomationFieldCatalog::NOVA_RECIPIENT_TYPES);
        $this->assertArrayHasKey('lead_owner', AutomationFieldCatalog::NOVA_RECIPIENT_TYPES);
        $this->assertSame('any', AutomationFieldCatalog::NOVA_RECIPIENT_TYPES['lead_owner']['subject']);
        $this->assertArrayNotHasKey('client', AutomationFieldCatalog::NOVA_RECIPIENT_TYPES);
    }

    public function test_deal_automation_sends_nova_message_to_deal_owner_lead_owner_and_custom_email(): void
    {
        Http::fake([
            'https://uns.test/v1/nova/send-sync' => Http::response([
                'success' => true,
                'messageId' => 'nova-deal-1',
            ], 200),
        ]);

        $dealOwnerUser = new User;
        $dealOwnerUser->email = 'deal.owner@hibarr.de';

        $leadAgent = new LeadAgent;
        $leadAgent->setRelation('user', $dealOwnerUser);

        $leadOwnerUser = new User;
        $leadOwnerUser->email = 'lead.owner@hibarr.de';

        $contact = new Lead;
        $contact->id = 77;
        $contact->setRelation('leadOwner', $leadOwnerUser);

        $deal = new Deal;
        $deal->id = 42;
        $deal->company_id = 1;
        $deal->setRelation('leadAgent', $leadAgent);
        $deal->setRelation('contact', $contact);

        $automation = new DealAutomation(['name' => 'Deal Nova Alert']);
        $automation->id = 5;

        $action = new DealAutomationAction([
            'action_type' => 'send_nova_message',
            'title' => 'Deal {{name}}',
            'content' => 'Client {{lead_field_client_name}} moved (blocked: {{lead_marketing_ip_address}}).',
            'recipient_types' => ['deal_agent', 'lead_owner', 'custom_email'],
            'recipient_emails' => "ops@hibarr.de, not-an-email\ndeal.owner@hibarr.de",
        ]);

        ['service' => $service, 'logs' => $logs] = $this->makeService([
            'name' => 'Villa Deal',
            'lead_field_client_name' => 'Jane Doe',
            'lead_marketing_ip_address' => '1.2.3.4',
        ]);

        $this->invokePerformAction($service, $deal, $action, $automation);

        Http::assertSent(function ($request) {
            return $request->url() === 'https://uns.test/v1/nova/send-sync'
                && $request['event'] === 'CRM_DEAL_AUTOMATION_NOVA'
                && $request['data']['emails'] === ['deal.owner@hibarr.de', 'lead.owner@hibarr.de', 'ops@hibarr.de']
                && $request['data']['title'] === 'Deal Villa Deal'
                && $request['data']['message'] === 'Client Jane Doe moved (blocked: ).';
        });

        $this->assertCount(1, $logs);
        $this->assertSame(DealAutomationLog::STATUS_SUCCESS, $logs[0]['status']);
        $this->assertSame('nova', $logs[0]['channel']);
        $this->assertSame('nova-deal-1', $logs[0]['details']['message_id']);
        $this->assertSame(['deal.owner@hibarr.de', 'lead.owner@hibarr.de', 'ops@hibarr.de'], $logs[0]['details']['recipients']);
    }

    public function test_lead_automation_sends_nova_message_defaulting_to_lead_owner_without_title(): void
    {
        Http::fake([
            'https://uns.test/v1/nova/send-sync' => Http::response([
                'success' => true,
                'messageId' => 'nova-lead-1',
            ], 200),
        ]);

        $owner = new User;
        $owner->email = 'agent@hibarr.de';

        $lead = new Lead;
        $lead->id = 99;
        $lead->company_id = 1;
        $lead->client_email = 'external.client@gmail.com';
        $lead->setRelation('leadOwner', $owner);

        $automation = new DealAutomation(['name' => 'Lead Nova Alert', 'subject_type' => DealAutomation::SUBJECT_LEAD]);
        $automation->id = 8;

        $action = new DealAutomationAction([
            'action_type' => 'send_nova_message',
            'title' => null,
            'content' => 'New lead {{client_name}} needs a call.',
            'recipient_types' => null,
        ]);

        ['service' => $service, 'logs' => $logs] = $this->makeService([
            'client_name' => 'Max Mustermann',
        ]);

        $this->invokePerformAction($service, $lead, $action, $automation);

        Http::assertSent(function ($request) {
            return $request->url() === 'https://uns.test/v1/nova/send-sync'
                && $request['event'] === 'CRM_LEAD_AUTOMATION_NOVA'
                && $request['data']['emails'] === ['agent@hibarr.de']
                && ! array_key_exists('title', $request['data'])
                && $request['data']['message'] === 'New lead Max Mustermann needs a call.';
        });

        $this->assertCount(1, $logs);
        $this->assertSame(DealAutomationLog::STATUS_SUCCESS, $logs[0]['status']);
        $this->assertSame('nova', $logs[0]['channel']);
    }

    public function test_skips_when_no_recipients_resolve_and_ignores_client_role(): void
    {
        Http::fake();

        $lead = new Lead;
        $lead->id = 101;
        $lead->company_id = 1;
        $lead->client_email = 'external@gmail.com';
        $lead->setRelation('leadOwner', null);

        $automation = new DealAutomation(['name' => 'No Owner Alert', 'subject_type' => DealAutomation::SUBJECT_LEAD]);
        $automation->id = 9;

        $action = new DealAutomationAction([
            'action_type' => 'send_nova_message',
            'content' => 'Hello',
            'recipient_types' => ['client', 'lead_owner'],
        ]);

        ['service' => $service, 'logs' => $logs] = $this->makeService();
        $this->invokePerformAction($service, $lead, $action, $automation);

        Http::assertNothingSent();
        $this->assertCount(1, $logs);
        $this->assertSame(DealAutomationLog::STATUS_SKIPPED, $logs[0]['status']);
        $this->assertSame('nova', $logs[0]['channel']);
    }

    public function test_logs_failure_when_uns_returns_error(): void
    {
        Http::fake([
            'https://uns.test/v1/nova/send-sync' => Http::response([
                'success' => false,
                'error' => 'Nova bot API error 429: rate limit',
            ], 502),
        ]);

        $owner = new User;
        $owner->email = 'agent@hibarr.de';

        $lead = new Lead;
        $lead->id = 102;
        $lead->company_id = 1;
        $lead->setRelation('leadOwner', $owner);

        $automation = new DealAutomation(['name' => 'Rate Limited', 'subject_type' => DealAutomation::SUBJECT_LEAD]);
        $automation->id = 10;

        $action = new DealAutomationAction([
            'action_type' => 'send_nova_message',
            'content' => 'Ping',
            'recipient_types' => ['lead_owner'],
        ]);

        ['service' => $service, 'logs' => $logs] = $this->makeService();
        $this->invokePerformAction($service, $lead, $action, $automation);

        $this->assertCount(1, $logs);
        $this->assertSame(DealAutomationLog::STATUS_FAILED, $logs[0]['status']);
        $this->assertSame('nova', $logs[0]['channel']);
        $this->assertSame(502, $logs[0]['details']['response_status']);
        $this->assertSame('Nova bot API error 429: rate limit', $logs[0]['details']['error']);
    }

    public function test_blocks_send_attempt_when_owner_or_custom_email_is_not_hibarr_de(): void
    {
        Http::fake();

        $externalOwner = new User;
        $externalOwner->email = 'contractor@gmail.com';

        $lead = new Lead;
        $lead->id = 103;
        $lead->company_id = 1;
        $lead->setRelation('leadOwner', $externalOwner);

        $automation = new DealAutomation(['name' => 'External Owner', 'subject_type' => DealAutomation::SUBJECT_LEAD]);
        $automation->id = 11;

        $action = new DealAutomationAction([
            'action_type' => 'send_nova_message',
            'content' => 'Should not be sent',
            'recipient_types' => ['lead_owner', 'custom_email'],
            'recipient_emails' => 'other@sub.hibarr.de, nope@nothibarr.de',
        ]);

        ['service' => $service, 'logs' => $logs] = $this->makeService();
        $this->invokePerformAction($service, $lead, $action, $automation);

        Http::assertNothingSent();
        $this->assertCount(1, $logs);
        $this->assertSame(DealAutomationLog::STATUS_SKIPPED, $logs[0]['status']);
        $this->assertSame('nova', $logs[0]['channel']);
        $this->assertSame(
            ['contractor@gmail.com', 'other@sub.hibarr.de', 'nope@nothibarr.de'],
            $logs[0]['details']['skipped_recipients']
        );
    }

    public function test_filters_out_non_hibarr_recipients_from_mixed_list_before_calling_uns(): void
    {
        Http::fake([
            'https://uns.test/v1/nova/send-sync' => Http::response([
                'success' => true,
                'messageId' => 'nova-mixed-1',
            ], 200),
        ]);

        $dealOwner = new User;
        $dealOwner->email = 'valid@hibarr.de';

        $leadAgent = new LeadAgent;
        $leadAgent->setRelation('user', $dealOwner);

        $externalLeadOwner = new User;
        $externalLeadOwner->email = 'partner@external.org';

        $contact = new Lead;
        $contact->id = 88;
        $contact->setRelation('leadOwner', $externalLeadOwner);

        $deal = new Deal;
        $deal->id = 55;
        $deal->company_id = 1;
        $deal->setRelation('leadAgent', $leadAgent);
        $deal->setRelation('contact', $contact);

        $automation = new DealAutomation(['name' => 'Mixed Recipients']);
        $automation->id = 12;

        $action = new DealAutomationAction([
            'action_type' => 'send_nova_message',
            'content' => 'Mixed test',
            'recipient_types' => ['deal_agent', 'lead_owner', 'custom_email'],
            'recipient_emails' => 'outsider@gmail.com, staff@hibarr.de',
        ]);

        ['service' => $service, 'logs' => $logs] = $this->makeService();
        $this->invokePerformAction($service, $deal, $action, $automation);

        Http::assertSent(function ($request) {
            return $request['data']['emails'] === ['valid@hibarr.de', 'staff@hibarr.de'];
        });

        $this->assertCount(1, $logs);
        $this->assertSame(DealAutomationLog::STATUS_SUCCESS, $logs[0]['status']);
        $this->assertSame(['valid@hibarr.de', 'staff@hibarr.de'], $logs[0]['details']['recipients']);
        $this->assertSame(['partner@external.org', 'outsider@gmail.com'], $logs[0]['details']['skipped_recipients']);
    }

    public function test_sends_a_message_whose_content_is_the_string_zero(): void
    {
        Http::fake([
            'https://uns.test/v1/nova/send-sync' => Http::response(['success' => true, 'messageId' => 'nova-zero'], 200),
        ]);

        $owner = new User;
        $owner->email = 'agent@hibarr.de';

        $lead = new Lead;
        $lead->id = 7;
        $lead->company_id = 1;
        $lead->setRelation('leadOwner', $owner);

        $automation = new DealAutomation(['name' => 'Zero', 'subject_type' => DealAutomation::SUBJECT_LEAD]);
        $automation->id = 11;

        $action = new DealAutomationAction([
            'action_type' => 'send_nova_message',
            'content' => '0',
            'recipient_types' => ['lead_owner'],
        ]);

        ['service' => $service, 'logs' => $logs] = $this->makeService();
        $this->invokePerformAction($service, $lead, $action, $automation);

        Http::assertSent(fn ($request) => $request['data']['message'] === '0');
        $this->assertSame(DealAutomationLog::STATUS_SUCCESS, $logs[0]['status']);
    }

    public function test_nova_email_helper_enforces_exact_hibarr_de_domain(): void
    {
        $this->assertTrue(AutomationFieldCatalog::isAllowedNovaEmail('Ayomide@HIBARR.de'));
        $this->assertFalse(AutomationFieldCatalog::isAllowedNovaEmail('user@sub.hibarr.de'));
        $this->assertFalse(AutomationFieldCatalog::isAllowedNovaEmail('user@nothibarr.de'));
        $this->assertFalse(AutomationFieldCatalog::isAllowedNovaEmail('user@gmail.com'));
        $this->assertFalse(AutomationFieldCatalog::isAllowedNovaEmail('hibarr.de'));
        $this->assertFalse(AutomationFieldCatalog::isAllowedNovaEmail(null));

        $parsed = AutomationFieldCatalog::parseNovaEmailTokens("a@hibarr.de, bad@gmail.com\nb@HIBARR.de; invalid");
        $this->assertSame(['a@hibarr.de', 'b@hibarr.de'], $parsed['valid']);
        $this->assertSame(['bad@gmail.com', 'invalid'], $parsed['invalid']);
    }
}
