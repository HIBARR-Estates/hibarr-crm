<?php

namespace App\Enums;

enum TeamVisibilityLevel: string
{
    case Hidden = 'hidden';
    case View = 'view';
    case Manage = 'manage';

    public function allows(\App\Services\Visibility\Ability $a): bool
    {
        return match ($a) {
            \App\Services\Visibility\Ability::View => $this !== self::Hidden,
            \App\Services\Visibility\Ability::Manage => $this === self::Manage,
            \App\Services\Visibility\Ability::Owner => false,
        };
    }
}
