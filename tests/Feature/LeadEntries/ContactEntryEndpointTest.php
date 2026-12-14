<?php

namespace Tests\Feature\LeadEntries;

use App\Http\Controllers\Api\DealContactApiController;
use App\Models\LeadEntry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * contact/entry: OL's delivery retry for an entry whose first delivery failed. The contact is already
 * in the CRM, so the call only files the entry (idempotent on its uuid) and never touches the contact.
 */
class ContactEntryEndpointTest extends LeadEntryTestCase
{
    /** @param array<string, mixed> $body */
    private function callEntry(array $body, ?int $companyId = null)
    {
        $request = Request::create('/api/v1/contact/entry', 'POST', $body);
        $request->headers->set('X-COMPANY-ID', (string) ($companyId ?? $this->companyId));

        return (new DealContactApiController)->receiveEntry($request);
    }

    public function test_it_stores_the_entry_for_an_existing_contact(): void
    {
        $response = $this->callEntry(['contact_id' => $this->leadId, 'entry' => $this->entryPayload()]);

        $this->assertSame(200, $response->getStatusCode());
        $data = $response->getData(true);
        $this->assertSame('success', $data['status']);
        $this->assertSame($this->leadId, $data['contact_id']);
        $this->assertSame('0193a1c2-0000-7000-8000-000000000001', $data['entry_uuid']);
        $this->assertSame(1, LeadEntry::withoutGlobalScopes()->count());
    }

    public function test_a_re_send_of_the_same_entry_stores_nothing_twice(): void
    {
        $body = ['contact_id' => $this->leadId, 'entry' => $this->entryPayload()];

        $first = $this->callEntry($body)->getData(true);
        $second = $this->callEntry($body);

        $this->assertSame(200, $second->getStatusCode());
        $this->assertSame($first['entry_id'], $second->getData(true)['entry_id']);
        $this->assertSame(1, LeadEntry::withoutGlobalScopes()->count());
    }

    public function test_an_unknown_contact_is_a_404(): void
    {
        $response = $this->callEntry(['contact_id' => 999999, 'entry' => $this->entryPayload()]);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame(0, LeadEntry::withoutGlobalScopes()->count());
    }

    public function test_a_contact_of_another_company_is_a_404(): void
    {
        $response = $this->callEntry(['contact_id' => $this->leadId, 'entry' => $this->entryPayload()], $this->companyId + 1);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame(0, LeadEntry::withoutGlobalScopes()->count());
    }

    public function test_a_malformed_entry_is_a_422_and_stores_nothing(): void
    {
        $entry = $this->entryPayload();
        unset($entry['channel']['uuid']);

        $response = $this->callEntry(['contact_id' => $this->leadId, 'entry' => $entry]);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(0, LeadEntry::withoutGlobalScopes()->count());
    }

    public function test_the_contact_id_and_entry_are_required(): void
    {
        $this->assertSame(422, $this->callEntry(['entry' => $this->entryPayload()])->getStatusCode());
        $this->assertSame(422, $this->callEntry(['contact_id' => $this->leadId])->getStatusCode());
    }

    public function test_the_company_header_is_required(): void
    {
        $request = Request::create('/api/v1/contact/entry', 'POST', [
            'contact_id' => $this->leadId,
            'entry' => $this->entryPayload(),
        ]);

        $response = (new DealContactApiController)->receiveEntry($request);

        $this->assertSame(400, $response->getStatusCode());
    }

    public function test_a_malformed_contact_id_is_refused_instead_of_cast(): void
    {
        foreach ([[$this->leadId], (string) $this->leadId.'oops', (float) $this->leadId + 0.9, 0, -1] as $bad) {
            $response = $this->callEntry(['contact_id' => $bad, 'entry' => $this->entryPayload()]);

            $this->assertSame(422, $response->getStatusCode());
        }
        $this->assertSame(0, LeadEntry::withoutGlobalScopes()->count());
    }

    public function test_an_integer_string_contact_id_is_accepted(): void
    {
        $response = $this->callEntry(['contact_id' => (string) $this->leadId, 'entry' => $this->entryPayload()]);

        $this->assertSame(200, $response->getStatusCode());
    }

    public function test_an_entry_uuid_that_belongs_to_another_contact_is_refused(): void
    {
        DB::table('leads')->insert([
            'id' => $this->leadId + 1,
            'company_id' => $this->companyId,
            'client_name' => 'Other Lead',
            'client_email' => 'other@example.com',
            'lead_owner' => $this->userId,
            'added_by' => $this->userId,
            'hash' => md5('other'),
            'next_follow_up' => 'yes',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->assertSame(200, $this->callEntry(['contact_id' => $this->leadId, 'entry' => $this->entryPayload()])->getStatusCode());

        $response = $this->callEntry(['contact_id' => $this->leadId + 1, 'entry' => $this->entryPayload()]);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame($this->leadId, (int) LeadEntry::withoutGlobalScopes()->value('lead_id'));
    }
}
