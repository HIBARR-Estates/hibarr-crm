<?php

namespace App\Services\Visibility;

enum Ability: string
{
    case View = 'view';
    case Manage = 'manage';
    case Owner = 'owner'; // Owner = delete/transfer: NO grants

    public static function fromPermission(string $permission): self
    {
        return match (true) {
            str_starts_with($permission, 'delete_') => self::Owner,
            str_starts_with($permission, 'edit_'), str_starts_with($permission, 'add_') => self::Manage,
            default => self::View,
        };
    }
}
