<?php

namespace Tests\Unit\Automation;

use App\Http\Controllers\DealAutomationController;
use App\Models\Deal;
use App\Models\DealAutomation;
use App\Models\Lead;
use App\Services\ConditionEvaluatorService;
use App\Services\DealAutomationService;
use App\Services\FieldResolverService;
use App\Services\Notifications\MailDeliveryRecorder;
use App\Support\AutomationV2Feature;
use Mockery;
use ReflectionMethod;
use Tests\Concerns\SetsFeatureFlags;
use Tests\TestCase;

/**
 * Running an automation by hand ("Run now"): every refusal happens before anything touches the
 * database, so these run in memory like the other automation unit tests.
 */
class ManualRunTest extends TestCase
{
    use SetsFeatureFlags;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setFeatureFlag(AutomationV2Feature::FLAG, true);
        // Keeps the paid-deal check off the database.
        $this->setFeatureFlag('packages.online-payment', false);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    private function automation(array $attributes = []): DealAutomation
    {
        $automation = new DealAutomation(array_merge([
            'name' => 'Welcome',
            'subject_type' => DealAutomation::SUBJECT_DEAL,
            'trigger' => DealAutomation::TRIGGER_MANUAL,
            'active' => true,
        ], $attributes));
        $automation->id = 5;
        $automation->setRelation('conditions', collect());
        $automation->setRelation('actions', collect());

        return $automation;
    }

    private function deal(array $attributes = []): Deal
    {
        $deal = new Deal;
        $deal->id = 7;
        $deal->lead_pipeline_id = 1;
        $deal->is_locked = false;
        foreach ($attributes as $key => $value) {
            $deal->{$key} = $value;
        }

        return $deal;
    }

    /** The real service with its protected collaborators open to mocking. */
    private function partialService(): DealAutomationService&\Mockery\MockInterface
    {
        $service = Mockery::mock(DealAutomationService::class, [
            Mockery::mock(FieldResolverService::class),
            Mockery::mock(ConditionEvaluatorService::class),
            new MailDeliveryRecorder,
        ])->makePartial();
        $service->shouldAllowMockingProtectedMethods();

        return $service;
    }

    private function outcome(Deal|Lead $subject, DealAutomation $automation): string
    {
        return $this->partialService()->runManual($subject, $automation)['outcome'];
    }

    public function test_a_paused_automation_is_not_run(): void
    {
        $this->assertSame(
            DealAutomationService::MANUAL_INACTIVE,
            $this->outcome($this->deal(), $this->automation(['active' => false])),
        );
    }

    public function test_a_lead_automation_cannot_run_on_a_deal_and_the_other_way_round(): void
    {
        $this->assertSame(
            DealAutomationService::MANUAL_WRONG_SUBJECT,
            $this->outcome($this->deal(), $this->automation(['subject_type' => DealAutomation::SUBJECT_LEAD])),
        );

        $lead = new Lead;
        $lead->id = 3;

        $this->assertSame(
            DealAutomationService::MANUAL_WRONG_SUBJECT,
            $this->outcome($lead, $this->automation(['subject_type' => DealAutomation::SUBJECT_DEAL])),
        );
    }

    public function test_a_pipeline_scoped_automation_only_runs_on_that_pipelines_deals(): void
    {
        $scoped = $this->automation(['pipeline_id' => 2]);

        $this->assertSame(
            DealAutomationService::MANUAL_OUT_OF_SCOPE,
            $this->outcome($this->deal(['lead_pipeline_id' => 1]), $scoped),
        );
    }

    public function test_locked_deals_are_left_alone(): void
    {
        $this->assertSame(
            DealAutomationService::MANUAL_EXCLUDED,
            $this->outcome($this->deal(['is_locked' => true]), $this->automation()),
        );
    }

    public function test_conditions_still_have_to_hold(): void
    {
        $service = $this->partialService();
        $service->shouldReceive('hasPendingRun')->andReturn(false);
        $service->shouldReceive('evaluateConditions')->once()->andReturn(false);
        $service->shouldNotReceive('executeActions');

        $result = $service->runManual($this->deal(), $this->automation());

        $this->assertSame(DealAutomationService::MANUAL_CONDITIONS_NOT_MET, $result['outcome']);
        $this->assertNull($result['run_id']);
    }

    public function test_an_accepted_run_executes_the_actions_and_reports_its_run_id(): void
    {
        $service = $this->partialService();
        $service->shouldReceive('hasPendingRun')->andReturn(false);
        $service->shouldReceive('evaluateConditions')->andReturn(true);
        $service->shouldReceive('claimImmediateRun')->andReturn(true);
        $service->shouldReceive('executeActions')
            ->once()
            ->withArgs(fn ($subject, $automation, $resume, $runId, $trigger) => $resume === null
                && $runId === null
                && $trigger === DealAutomation::TRIGGER_MANUAL)
            ->andReturn(true);

        $result = $service->runManual($this->deal(), $this->automation());

        $this->assertSame(DealAutomationService::MANUAL_RAN, $result['outcome']);
    }

    public function test_a_double_click_does_not_run_it_twice(): void
    {
        $service = $this->partialService();
        $service->shouldReceive('hasPendingRun')->andReturn(false);
        $service->shouldReceive('evaluateConditions')->andReturn(true);
        $service->shouldReceive('claimImmediateRun')->andReturn(false);
        $service->shouldNotReceive('executeActions');

        $this->assertSame(
            DealAutomationService::MANUAL_DUPLICATE,
            $service->runManual($this->deal(), $this->automation())['outcome'],
        );
    }

    public function test_a_run_that_is_already_waiting_is_not_started_again(): void
    {
        $service = $this->partialService();
        $service->shouldReceive('evaluateConditions')->andReturn(true);
        $service->shouldReceive('hasPendingRun')->andReturn(true);
        $service->shouldNotReceive('executeActions');

        $this->assertSame(
            DealAutomationService::MANUAL_ALREADY_QUEUED,
            $service->runManual($this->deal(), $this->automation())['outcome'],
        );
    }

    public function test_manual_is_a_trigger_for_both_subject_types_and_v2_only(): void
    {
        $controller = new DealAutomationController;
        $method = new ReflectionMethod($controller, 'allowedTriggersFor');
        $method->setAccessible(true);

        $this->assertContains(DealAutomation::TRIGGER_MANUAL, $method->invoke($controller, DealAutomation::SUBJECT_DEAL));
        $this->assertContains(DealAutomation::TRIGGER_MANUAL, $method->invoke($controller, DealAutomation::SUBJECT_LEAD));

        $this->setFeatureFlag(AutomationV2Feature::FLAG, false);
        $this->assertFalse(AutomationV2Feature::supportsAutomation($this->automation()));
    }
}
