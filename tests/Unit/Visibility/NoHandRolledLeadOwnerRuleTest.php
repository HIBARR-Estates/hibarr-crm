<?php

namespace Tests\Unit\Visibility;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Lead visibility goes through PermissionService + LeadAccess so team and
 * relationship-manager grants apply everywhere. A hand-rolled
 * `where('lead_owner', <current user>)` silently skips them. The three files
 * below are deliberate: personal "mine" numbers, call routing, and attendance
 * confirmation are about the owner themself, not about who may see a lead.
 */
class NoHandRolledLeadOwnerRuleTest extends TestCase
{
    private const ALLOWED = [
        'app/Models/SoftphoneCallPoolAgent.php',
        'app/Services/Dashboard/DashboardMetricsService.php',
        'app/Services/MeetingAttendanceConfirmationService.php',
    ];

    public function test_no_new_hand_rolled_lead_owner_visibility_rules(): void
    {
        $root = dirname(__DIR__, 3);
        $offenders = [];

        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/app', RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $relative = str_replace($root.'/', '', $file->getPathname());
            if (in_array($relative, self::ALLOWED, true)) {
                continue;
            }

            $lines = file($file->getPathname());
            foreach ($lines as $number => $line) {
                if (preg_match('/where\(\s*[\'"](leads\.)?lead_owner[\'"]\s*,\s*(user\(\)->id|\$user->id|\$userId)/', $line)) {
                    $offenders[] = $relative.':'.($number + 1);
                }
            }
        }

        $this->assertSame(
            [],
            $offenders,
            "Use LeadAccess::applyOwned() / PermissionService instead of a hand-rolled lead_owner rule:\n".implode("\n", $offenders)
        );
    }
}
