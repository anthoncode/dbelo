<?php

namespace Tests\Feature;

use App\Support\CloudflareIps;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\IpUtils;
use Tests\TestCase;

/**
 * Who is allowed to tell this application who the visitor is.
 *
 * These are not tests of a config value. Request::ip() decides whether a
 * block applies, whose rate counter goes up, and whose download quota is
 * spent — so "the header is believed from Cloudflare and from nobody else"
 * is a security property, and the way to hold a security property still is
 * to let a test fail when it moves.
 *
 * The probe route is defined inside each test rather than in routes/web.php:
 * TrustProxies is global middleware, so it runs on any route at all, and a
 * route that exists only during the test cannot be reached in production.
 */
class TrustedProxyTest extends TestCase
{
    /**
     * Ask the application, from a given sender, who it thinks is calling.
     */
    private function visitorSeenFrom(string $sender, string $forwardedFor): string
    {
        Route::get('/__trusted-proxy-probe', fn (Request $request) => $request->ip());

        return (string) $this->call(
            'GET',
            '/__trusted-proxy-probe',
            server: [
                'REMOTE_ADDR' => $sender,
                'HTTP_X_FORWARDED_FOR' => $forwardedFor,
            ],
        )->assertOk()->getContent();
    }

    public function test_a_request_forwarded_by_cloudflare_is_attributed_to_the_visitor(): void
    {
        // 104.16.0.1 sits inside the published 104.16.0.0/13.
        $this->assertSame(
            '203.0.113.9',
            $this->visitorSeenFrom('104.16.0.1', '203.0.113.9'),
            'Behind the proxy the visitor must survive, or every visitor becomes Cloudflare.',
        );
    }

    public function test_a_request_forwarded_by_a_stranger_keeps_the_strangers_address(): void
    {
        // Anyone at all, claiming to be forwarding for somebody else.
        $this->assertSame(
            '198.51.100.7',
            $this->visitorSeenFrom('198.51.100.7', '203.0.113.9'),
            'An untrusted sender must not be able to choose the address it is judged by.',
        );
    }

    public function test_the_published_ranges_cover_cloudflare_and_nothing_else(): void
    {
        $ranges = CloudflareIps::all();

        $this->assertTrue(
            IpUtils::checkIp('104.16.0.1', $ranges),
            'A Cloudflare address is not matched by the list it came from.',
        );

        $this->assertTrue(
            IpUtils::checkIp('2606:4700::1111', $ranges),
            'The v6 ranges are in the list but are not matching.',
        );

        $this->assertFalse(
            IpUtils::checkIp('198.51.100.7', $ranges),
            'The list matches an address that is not Cloudflare, which would be a hole.',
        );

        // A typo in a mask is the failure mode that would quietly widen the
        // list — 104.16.0.0/1 would swallow half the internet and still look
        // like a Cloudflare range at a glance.
        foreach ($ranges as $range) {
            $this->assertMatchesRegularExpression(
                '#^[0-9a-f.:]+/\d{1,3}$#i',
                $range,
                "“{$range}” is not a CIDR range.",
            );
        }
    }
}
