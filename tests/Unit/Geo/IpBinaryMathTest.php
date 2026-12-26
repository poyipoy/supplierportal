<?php

namespace Tests\Unit\Geo;

use App\Services\Geo\IpBinaryMath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class IpBinaryMathTest extends TestCase
{
    public function test_normalizes_ipv4_ipv6_and_ipv4_mapped_ipv6(): void
    {
        $v4 = IpBinaryMath::normalize('103.10.66.1');
        $this->assertSame(['family' => 4, 'bin' => inet_pton('103.10.66.1')], $v4);

        $mappedDotted = IpBinaryMath::normalize('::ffff:103.10.66.1');
        $this->assertSame(['family' => 4, 'bin' => inet_pton('103.10.66.1')], $mappedDotted);

        $mappedHex = IpBinaryMath::normalize('::ffff:670a:4201');
        $this->assertSame(['family' => 4, 'bin' => inet_pton('103.10.66.1')], $mappedHex);

        $v6 = IpBinaryMath::normalize('2001:df0:40::1');
        $this->assertSame(['family' => 6, 'bin' => inet_pton('2001:df0:40::1')], $v6);

        $this->assertNull(IpBinaryMath::normalize(''));
        $this->assertNull(IpBinaryMath::normalize('not-an-ip'));
        $this->assertNull(IpBinaryMath::normalize('999.10.66.1'));
    }

    #[DataProvider('privateAndReservedIps')]
    public function test_detects_private_loopback_cgnat_and_reserved_ips(string $ip, bool $expectedPrivate): void
    {
        $this->assertSame($expectedPrivate, IpBinaryMath::isPrivateOrReserved($ip));
    }

    public static function privateAndReservedIps(): array
    {
        return [
            'ipv4 loopback' => ['127.0.0.1', true],
            'rfc1918 10/8' => ['10.20.30.40', true],
            'rfc1918 172.16/12' => ['172.16.5.1', true],
            'rfc1918 192.168/16' => ['192.168.1.10', true],
            'ipv4 link-local' => ['169.254.10.20', true],
            'rfc6598 cgnat start' => ['100.64.0.1', true],
            'rfc6598 cgnat end' => ['100.127.255.254', true],
            'ipv6 loopback' => ['::1', true],
            'ipv6 unique local' => ['fc00::1', true],
            'ipv6 link-local' => ['fe80::1', true],
            'mapped ipv4 loopback' => ['::ffff:127.0.0.1', true],
            'mapped ipv4 private' => ['::ffff:10.0.0.5', true],
            'mapped ipv4 cgnat' => ['::ffff:100.64.1.1', true],
            'public indonesia ipv4' => ['103.10.66.1', false],
            'public us ipv4' => ['8.8.8.8', false],
            'public adjacent to cgnat low' => ['100.63.255.255', false],
            'public adjacent to cgnat high' => ['100.128.0.0', false],
            'public indonesia ipv6' => ['2001:df0:40::1', false],
            'mapped public ipv4' => ['::ffff:103.10.66.1', false],
        ];
    }

    public function test_parses_configured_cidrs_and_rejects_wildcards_or_invalid_entries(): void
    {
        $parsed = IpBinaryMath::parseConfiguredCidrs(
            ' 103.10.66.1 , 8.8.8.0/24 , *, 0.0.0.0/0, ::/0, 2001:df0:40::/48, ::ffff:8.8.8.0/120, ::ffff:8.8.8.0/96, ::ffff:8.8.8.0/24, 10.0.0.0/024, ::ffff:8.8.8.0/0120, 103.10.66.0/33, 2001:df0::/129, 103.10.66.0/-1, 103.10.66.0/abc, garbage, 8.8.8.0/24 '
        );

        $this->assertSame([
            '103.10.66.1',
            '8.8.8.0/24',
            '2001:df0:40::/48',
            '::ffff:8.8.8.0/120',
        ], $parsed);

        $this->assertTrue(IpBinaryMath::matchesAnyCidr('8.8.8.42', ['::ffff:8.8.8.0/120']));
        $this->assertTrue(IpBinaryMath::matchesAnyCidr('::ffff:8.8.8.42', ['::ffff:8.8.8.0/120']));
        $this->assertFalse(IpBinaryMath::matchesAnyCidr('8.8.9.1', ['::ffff:8.8.8.0/120']));
        $this->assertFalse(IpBinaryMath::matchesAnyCidr('8.8.8.42', ['::ffff:8.8.8.0/24']));
        $this->assertFalse(IpBinaryMath::matchesAnyCidr('8.8.8.42', ['::ffff:8.8.8.0/96']));
    }

    public function test_matches_ipv4_ipv6_and_mapped_addresses_against_cidrs(): void
    {
        $cidrs = ['8.8.8.0/24', '103.10.66.10', '2001:df0:40::/48'];

        $this->assertTrue(IpBinaryMath::matchesAnyCidr('8.8.8.0', $cidrs));
        $this->assertTrue(IpBinaryMath::matchesAnyCidr('8.8.8.255', $cidrs));
        $this->assertTrue(IpBinaryMath::matchesAnyCidr('::ffff:8.8.8.42', $cidrs));
        $this->assertFalse(IpBinaryMath::matchesAnyCidr('8.8.9.0', $cidrs));
        $this->assertFalse(IpBinaryMath::matchesAnyCidr('8.8.7.255', $cidrs));

        $this->assertTrue(IpBinaryMath::matchesAnyCidr('103.10.66.10', $cidrs));
        $this->assertFalse(IpBinaryMath::matchesAnyCidr('103.10.66.11', $cidrs));

        $this->assertTrue(IpBinaryMath::matchesAnyCidr('2001:df0:40::1', $cidrs));
        $this->assertTrue(IpBinaryMath::matchesAnyCidr('2001:df0:40:ffff:ffff:ffff:ffff:ffff', $cidrs));
        $this->assertFalse(IpBinaryMath::matchesAnyCidr('2001:df0:41::1', $cidrs));
        $this->assertFalse(IpBinaryMath::matchesAnyCidr('invalid', $cidrs));
    }

    public function test_computes_ipv4_range_end_including_non_cidr_counts_and_overflow_guard(): void
    {
        $this->assertSame(
            inet_pton('103.10.66.255'),
            IpBinaryMath::ipv4RangeEnd(inet_pton('103.10.66.0'), 256),
        );

        // Non-power-of-two count (3 x /24 = 768 addresses)
        $this->assertSame(
            inet_pton('103.10.68.255'),
            IpBinaryMath::ipv4RangeEnd(inet_pton('103.10.66.0'), 768),
        );

        // Single host at top boundary succeeds; count=2 overflows and returns null
        $this->assertSame(
            inet_pton('255.255.255.255'),
            IpBinaryMath::ipv4RangeEnd(inet_pton('255.255.255.255'), 1),
        );
        $this->assertNull(IpBinaryMath::ipv4RangeEnd(inet_pton('255.255.255.255'), 2));
        $this->assertNull(IpBinaryMath::ipv4RangeEnd(inet_pton('103.10.66.0'), 0));
    }

    public function test_computes_ipv6_prefix_bounds(): void
    {
        [$start48, $end48] = IpBinaryMath::ipv6PrefixBounds(inet_pton('2001:df0:40::abcd'), 48);
        $this->assertSame(inet_pton('2001:df0:40::'), $start48);
        $this->assertSame(inet_pton('2001:df0:40:ffff:ffff:ffff:ffff:ffff'), $end48);

        [$start29, $end29] = IpBinaryMath::ipv6PrefixBounds(inet_pton('2400:6180::1'), 29);
        $this->assertSame(inet_pton('2400:6180::'), $start29);
        $this->assertSame(inet_pton('2400:6187:ffff:ffff:ffff:ffff:ffff:ffff'), $end29);

        [$start128, $end128] = IpBinaryMath::ipv6PrefixBounds(inet_pton('2001:df0:40::1'), 128);
        $this->assertSame(inet_pton('2001:df0:40::1'), $start128);
        $this->assertSame(inet_pton('2001:df0:40::1'), $end128);

        $this->assertNull(IpBinaryMath::ipv6PrefixBounds(inet_pton('2001:df0:40::1'), -1));
        $this->assertNull(IpBinaryMath::ipv6PrefixBounds(inet_pton('2001:df0:40::1'), 129));
    }

    public function test_binary_add_one_and_sub_one_handle_carry_borrow_and_extremes(): void
    {
        $this->assertSame(inet_pton('103.10.67.0'), IpBinaryMath::addOne(inet_pton('103.10.66.255')));
        $this->assertSame(inet_pton('103.10.66.255'), IpBinaryMath::subOne(inet_pton('103.10.67.0')));

        $this->assertNull(IpBinaryMath::addOne(inet_pton('255.255.255.255')));
        $this->assertNull(IpBinaryMath::subOne(inet_pton('0.0.0.0')));

        $this->assertSame(
            inet_pton('2001:df0:41::'),
            IpBinaryMath::addOne(inet_pton('2001:df0:40:ffff:ffff:ffff:ffff:ffff')),
        );
        $this->assertSame(
            inet_pton('2001:df0:40:ffff:ffff:ffff:ffff:ffff'),
            IpBinaryMath::subOne(inet_pton('2001:df0:41::')),
        );
        $this->assertNull(IpBinaryMath::addOne(str_repeat("\xFF", 16)));
        $this->assertNull(IpBinaryMath::subOne(str_repeat("\x00", 16)));
    }

    public function test_outbound_ssrf_filter_blocks_special_use_multicast_and_transition_ranges(): void
    {
        foreach ([
            '127.0.0.1',
            '10.0.0.1',
            '169.254.169.254',
            '100.64.0.1',
            '192.0.0.1',
            '192.0.2.1',
            '198.18.0.1',
            '198.51.100.1',
            '203.0.113.1',
            '224.0.0.1',
            '::1',
            'fc00::1',
            'fe80::1',
            'ff02::1',
            '64:ff9b::103.10.66.1',
            '2002:670a:4201::1',
            '100::1',
            '2001:db8::1',
        ] as $blockedIp) {
            $this->assertTrue(IpBinaryMath::isNonRoutableForOutbound($blockedIp), "Expected {$blockedIp} to be blocked.");
        }

        $this->assertFalse(IpBinaryMath::isNonRoutableForOutbound('193.0.6.139'));
        $this->assertFalse(IpBinaryMath::isNonRoutableForOutbound('103.10.66.1'));
        $this->assertFalse(IpBinaryMath::isNonRoutableForOutbound('2001:67c:2e8:22::c100:68b'));
    }
}
