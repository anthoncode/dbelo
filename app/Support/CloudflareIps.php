<?php

namespace App\Support;

/**
 * The addresses Cloudflare itself speaks from.
 *
 * ── WHY THE LIST HAS TO EXIST ────────────────────────────────────────────
 *
 * Behind Cloudflare, every request reaches this server FROM Cloudflare. The
 * visitor's own address survives only inside X-Forwarded-For, and Laravel
 * ignores that header unless the machine that sent the request is a trusted
 * proxy. Untrusted, Request::ip() returns a Cloudflare address for
 * everybody at once — and in this application the client address is a
 * security decision, not a log field:
 *
 *   BlockIps        would block an entire Cloudflare datacentre, or nobody
 *   WatchTraffic    would count the whole planet as one very busy visitor
 *   Download quotas would be shared by every person on the site
 *
 * ── WHY NOT at: '*' ──────────────────────────────────────────────────────
 *
 * Because '*' means "believe X-Forwarded-For from anybody", which lets any
 * visitor claim to be any address: walking past a block, poisoning somebody
 * else's rate limit, inflating a download count. Naming the ranges keeps
 * the header believable from the one proxy that is really in front of this
 * site, and from nothing else.
 *
 * ── WHAT THIS DOES NOT DO ────────────────────────────────────────────────
 *
 * It does not force traffic through Cloudflare. The origin keeps its own
 * address and answers anyone who knows it; such a request does not come
 * from this list, so its X-Forwarded-For is ignored — correct behaviour,
 * but it means the proxy can be walked around by anyone who learns the
 * server's address. Closing that needs a firewall on the origin that only
 * admits these ranges, which shared hosting does not offer.
 *
 * ── KEEPING IT CURRENT ───────────────────────────────────────────────────
 *
 * Cloudflare publishes these at https://www.cloudflare.com/ips-v4 and
 * https://www.cloudflare.com/ips-v6, and changes them rarely. A range added
 * upstream but missing here does not break the site: requests arriving
 * through it are simply attributed to Cloudflare instead of to the visitor,
 * which shows up as one address suddenly accounting for a lot of traffic.
 *
 * Fetched from those two URLs on 20 December 2026.
 */
final class CloudflareIps
{
    /** @var list<string> */
    public const V4 = [
        '173.245.48.0/20',
        '103.21.244.0/22',
        '103.22.200.0/22',
        '103.31.4.0/22',
        '141.101.64.0/18',
        '108.162.192.0/18',
        '190.93.240.0/20',
        '188.114.96.0/20',
        '197.234.240.0/22',
        '198.41.128.0/17',
        '162.158.0.0/15',
        '104.16.0.0/13',
        '104.24.0.0/14',
        '172.64.0.0/13',
        '131.0.72.0/22',
    ];

    /** @var list<string> */
    public const V6 = [
        '2400:cb00::/32',
        '2606:4700::/32',
        '2803:f800::/32',
        '2405:b500::/32',
        '2405:8100::/32',
        '2a06:98c0::/29',
        '2c0f:f248::/32',
    ];

    /**
     * Both families, in the shape trustProxies() wants.
     *
     * @return list<string>
     */
    public static function all(): array
    {
        return [...self::V4, ...self::V6];
    }
}
