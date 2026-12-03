<?php

namespace Tests\Feature\Visibility;

use App\Models\Lead;
use App\Models\User;
use App\Services\PermissionService;
use Mockery;
use Tests\TestCase;

/**
 * Characterization of today's lead visibility via PermissionService::checkAccess.
 * Must stay green forever — do not edit to make later tasks pass.
 */
class LegacyVisibilityCharacterizationTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    /**
     * @return array<string, array{0: string, 1: int, 2: bool}>
     */
    public static function accessProvider(): array
    {
        // permission × actorUserId × expected canAccess
        // lead_owner=5, added_by=6; outsider=99
        return [
            'all owner' => ['all', 5, true],
            'all adder' => ['all', 6, true],
            'all outsider' => ['all', 99, true],
            'added owner' => ['added', 5, false],
            'added adder' => ['added', 6, true],
            'added outsider' => ['added', 99, false],
            'owned owner' => ['owned', 5, true],
            'owned adder' => ['owned', 6, false],
            'owned outsider' => ['owned', 99, false],
            'both owner' => ['both', 5, true],
            'both adder' => ['both', 6, true],
            'both outsider' => ['both', 99, false],
            'none owner' => ['none', 5, false],
            'none adder' => ['none', 6, false],
            'none outsider' => ['none', 99, false],
        ];
    }

    /**
     * @dataProvider accessProvider
     */
    public function test_legacy_lead_check_access(string $permission, int $userId, bool $expected): void
    {
        $lead = new Lead(['lead_owner' => 5, 'added_by' => 6]);

        /** @var User&\Mockery\MockInterface $user */
        $user = Mockery::mock(User::class)->makePartial();
        $user->id = $userId;
        $user->shouldReceive('permission')->with('view_lead')->andReturn($permission);

        $access = PermissionService::checkAccess($user, 'view_lead', $lead, [
            'added' => 'added_by',
            'owned' => 'lead_owner',
        ]);

        $this->assertSame($expected, $access['canAccess']);
    }
}
