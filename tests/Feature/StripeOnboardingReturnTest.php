<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Where an author lands after Stripe's verification pages. */
class StripeOnboardingReturnTest extends TestCase
{
    #[Test]
    public function website_authors_go_back_to_their_verify_page(): void
    {
        $this->get('/api/stripe/onboard/successful?to=web')
            ->assertRedirect(rtrim(config('app.website_url'), '/') . '/author/verify?stripe=complete');
        $this->get('/api/stripe/onboard/refresh')
            ->assertRedirect(rtrim(config('app.website_url'), '/') . '/author/verify?stripe=refresh');
    }

    #[Test]
    public function app_authors_are_handed_back_to_the_app(): void
    {
        $this->get('/api/stripe/onboard/successful?to=app')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/html; charset=utf-8')
            ->assertSee('sbareads://stripe-return?status=complete', false)
            ->assertSee('Open the SBA Reads app');
        $this->get('/api/stripe/onboard/refresh?to=app')
            ->assertSee('sbareads://stripe-return?status=refresh', false)
            ->assertSee('fresh link');
    }

    #[Test]
    public function return_links_point_at_this_server_not_the_old_domain(): void
    {
        $this->assertStringNotContainsString('surprises.ng', route('stripe-onboard-success', ['to' => 'app']));
        $this->assertStringEndsWith('/api/stripe/onboard/successful?to=app', route('stripe-onboard-success', ['to' => 'app']));
    }
}
