<?php

namespace App\Http\Middleware;

use Illuminate\Cookie\Middleware\EncryptCookies as Middleware;

class EncryptCookies extends Middleware
{
    /**
     * The names of the cookies that should not be encrypted.
     *
     * @var array
     */
    protected $except = [
        // Written by the Meetings page from JS (it is the browser that knows
        // how many rows fit) and read back on the next cold load to size the
        // first page. An encrypted cookie can't be set client-side, and there
        // is nothing sensitive in a row count.
        'hibarr_meetings_per_page_hint',
        // Same reason: the browser owns whether the "next up" cards show, and
        // the list query has to know, because it leaves their meetings out.
        'hibarr_meetings_next_up',
        // And whether the page opens on the calendar or the list: the server
        // only prepares the month grid for the calendar, so it has to know
        // which one this browser lands on before the first response.
        'hibarr_meetings_view',
        // The Mine / Team / All pill each list last had, written by the browser (RecordScope).
        'hibarr_scope_leads',
        'hibarr_scope_deals',
        'hibarr_scope_tasks',
        'hibarr_scope_meetings',
        'hibarr_scope_calls',
    ];
}
