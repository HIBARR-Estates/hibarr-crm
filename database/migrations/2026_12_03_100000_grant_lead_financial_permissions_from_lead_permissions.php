<?php

use App\Services\FinancialAssessment\LeadFinancialPermissionBackfill;
use Illuminate\Database\Migrations\Migration;

/**
 * Carries today's lead access over to the lead financial permissions: whoever can view leads
 * can view their financials, and whoever can edit leads can edit and finalise them. Runs after
 * 2026_12_02_100000_add_lead_financial_permissions, which creates the permissions and gives
 * them to company admins. Rows that already exist are left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(LeadFinancialPermissionBackfill::class)->run();
    }

    public function down(): void
    {
        // Nothing to undo: the permissions are removed by the migration that created them.
    }
};
