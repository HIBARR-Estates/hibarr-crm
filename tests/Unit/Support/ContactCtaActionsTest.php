<?php

namespace Tests\Unit\Support;

use App\Support\ContactCtaActions;
use PHPUnit\Framework\TestCase;

class ContactCtaActionsTest extends TestCase
{
    public function test_nothing_saved_gives_the_defaults(): void
    {
        $this->assertSame(
            ['call' => 'call', 'whatsapp' => 'open_whatsapp', 'email' => 'compose_email'],
            ContactCtaActions::resolve(null)
        );
    }

    public function test_a_saved_action_that_is_allowed_for_its_method_is_kept(): void
    {
        $out = ContactCtaActions::resolve(['call' => 'log_action', 'email' => 'open_lead']);

        $this->assertSame('log_action', $out['call']);
        $this->assertSame('open_lead', $out['email']);
        $this->assertSame('open_whatsapp', $out['whatsapp']);
    }

    public function test_an_action_that_does_not_fit_its_method_falls_back_to_the_default(): void
    {
        // Opening WhatsApp makes no sense for a call; unknown values and non-strings are ignored too.
        $out = ContactCtaActions::resolve(['call' => 'open_whatsapp', 'whatsapp' => 'nope', 'email' => ['x']]);

        $this->assertSame(ContactCtaActions::DEFAULTS, $out);
    }
}
