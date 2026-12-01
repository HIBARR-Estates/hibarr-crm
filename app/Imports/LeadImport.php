<?php

namespace App\Imports;

use Maatwebsite\Excel\Concerns\ToArray;

class LeadImport implements ToArray
{
    protected array $processedData = [];

    public static function fields(): array
    {
        return array(
            array('id' => 'name', 'name' => __('modules.lead.clientName'), 'required' => 'Yes'),
            array('id' => 'email', 'name' => __('modules.lead.clientEmail'), 'required' => 'No'),
            array('id' => 'salutation', 'name' => __('app.salutation'), 'required' => 'No'),
            array('id' => 'gender', 'name' => __('app.gender'), 'required' => 'No'),
            array('id' => 'note', 'name' => __('app.note'), 'required' => 'No'),
            array('id' => 'notes', 'name' => 'Notes', 'required' => 'No'),
            array('id' => 'company_name', 'name' => __('modules.lead.companyName'), 'required' => 'No'),
            array('id' => 'company_website', 'name' => __('modules.lead.website'), 'required' => 'No'),
            array('id' => 'website', 'name' => __('modules.lead.website'), 'required' => 'No'),
            array('id' => 'mobile', 'name' => __('modules.lead.mobile'), 'required' => 'No'),
            array('id' => 'company_phone', 'name' => __('modules.client.officePhoneNumber'), 'required' => 'No'),
            array('id' => 'office_phone', 'name' => __('modules.client.officePhoneNumber'), 'required' => 'No'),
            array('id' => 'office', 'name' => __('modules.client.officePhoneNumber'), 'required' => 'No'),
            array('id' => 'country', 'name' => __('app.country'), 'required' => 'No'),
            array('id' => 'state', 'name' => __('modules.stripeCustomerAddress.state'), 'required' => 'No'),
            array('id' => 'city', 'name' => __('modules.stripeCustomerAddress.city'), 'required' => 'No'),
            array('id' => 'postal_code', 'name' => __('modules.stripeCustomerAddress.postalCode'), 'required' => 'No'),
            array('id' => 'address', 'name' => __('app.address'), 'required' => 'No'),
            array('id' => 'source', 'name' => __('modules.lead.leadSource'), 'required' => 'No'),
            array('id' => 'category', 'name' => __('modules.lead.leadCategory'), 'required' => 'No'),
            array('id' => 'lifecycle_status', 'name' => __('modules.lead.lifecycleStatusImportField'), 'required' => 'No'),
            array('id' => 'added_by', 'name' => __('modules.lead.addedByImportField'), 'required' => 'No'),
            array('id' => 'referred_by', 'name' => __('modules.lead.referredByImportField'), 'required' => 'No'),
            array('id' => 'lead_owner', 'name' => __('modules.lead.leadOwnerImportField'), 'required' => 'No'),
        );
    }

    /**
     * Lower-case a spreadsheet header and strip everything but letters/digits, so
     * "Referred By", "referred_by" and "Referred-By (user ID)" can all be compared.
     */
    public static function normalizeHeader(string $header): string
    {
        $header = mb_strtolower(trim(strip_tags($header)));
        $header = preg_replace('/\(\s*user\s*id\s*\)/u', '', $header) ?? $header;

        return preg_replace('/[^\p{L}\p{N}]+/u', '', $header) ?? '';
    }

    /**
     * Extra header spellings (already normalised) accepted for a field id.
     *
     * @return array<string, array<int, string>>
     */
    public static function headerAliases(): array
    {
        return [
            'added_by' => ['addedby', 'addedbyid', 'addedbyuserid', 'createdby', 'createdbyid'],
            'referred_by' => ['referredby', 'referredbyid', 'referredbyuserid', 'referrer', 'referrerid', 'referredbyagent', 'referredbyagentid'],
            'lead_owner' => ['leadowner', 'leadownerid', 'leadowneruserid', 'owner', 'ownerid', 'assignedto'],
        ];
    }

    public function array(array $array): array
    {
        $this->processedData = $array;

        return $array;
    }

    public function getProcessedData(): array
    {
        return $this->processedData;
    }

}
