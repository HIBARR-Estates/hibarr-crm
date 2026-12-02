<?php

namespace App\Services\Visibility;

enum Entity: string
{
    case Leads = 'leads';
    case Deals = 'deals';
    case Tasks = 'tasks';
    case Calls = 'calls';
    case Meetings = 'meetings';

    public function column(): string
    {
        return $this->value.'_level';
    }
}
