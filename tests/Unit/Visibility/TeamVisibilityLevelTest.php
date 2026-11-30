<?php

namespace Tests\Unit\Visibility;

use App\Enums\TeamVisibilityLevel;
use App\Services\Visibility\Ability;
use PHPUnit\Framework\TestCase;

class TeamVisibilityLevelTest extends TestCase
{
    /**
     * @return array<string, array{0: TeamVisibilityLevel, 1: Ability, 2: bool}>
     */
    public static function allowsProvider(): array
    {
        return [
            'hidden view' => [TeamVisibilityLevel::Hidden, Ability::View, false],
            'hidden manage' => [TeamVisibilityLevel::Hidden, Ability::Manage, false],
            'hidden owner' => [TeamVisibilityLevel::Hidden, Ability::Owner, false],
            'view view' => [TeamVisibilityLevel::View, Ability::View, true],
            'view manage' => [TeamVisibilityLevel::View, Ability::Manage, false],
            'view owner' => [TeamVisibilityLevel::View, Ability::Owner, false],
            'manage view' => [TeamVisibilityLevel::Manage, Ability::View, true],
            'manage manage' => [TeamVisibilityLevel::Manage, Ability::Manage, true],
            'manage owner' => [TeamVisibilityLevel::Manage, Ability::Owner, false],
        ];
    }

    /**
     * @dataProvider allowsProvider
     */
    public function test_allows(TeamVisibilityLevel $level, Ability $ability, bool $expected): void
    {
        $this->assertSame($expected, $level->allows($ability));
    }
}
