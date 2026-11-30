<?php

declare(strict_types=1);

namespace ReBuji\Tests\Install;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReBuji\Install\ProbeRedirect;

/**
 * @author shimomo
 */
final class ProbeRedirectTest extends TestCase
{
    #[Test]
    public function namesThePublicUrlARedirectLeadsElsewhere(): void
    {
        $this->assertSame('https://www.example.jp/anpi', ProbeRedirect::elsewhere('https://www.example.jp/anpi/install/probe/0123abcd?from=console', 'https://example.jp/anpi'));
        $this->assertSame('https://example.jp/anpi', ProbeRedirect::elsewhere('https://example.jp/anpi/install/probe/0123abcd', 'http://example.jp/anpi/'));
        $this->assertNull(ProbeRedirect::elsewhere('https://example.jp/login', 'https://example.jp/anpi'));
        $this->assertSame('https://www.example.jp/anpi', ProbeRedirect::target('https://www.example.jp/anpi/install/probe/0123abcd?from=console', 'https://example.jp/anpi'));
    }

    #[Test]
    public function takesTheTypedUrlWrittenAnotherWayAsNowhereElse(): void
    {
        // A trailing / on the typed URL, and the scheme and host in either case, name the same place (RFC 3986 6.2.2.1).
        foreach ([
            ['https://example.com/re-buji/install/probe/0123abcd/', 'https://example.com/re-buji/'],
            ['https://EXAMPLE.com/re-buji/install/probe/0123abcd', 'https://example.com/re-buji'],
            ['https://example.com/re-buji/install/probe/0123abcd', 'HTTPS://Example.COM/re-buji/'],
        ] as [$location, $publicUrl]) {
            $this->assertNull(ProbeRedirect::elsewhere($location, $publicUrl), $location . ' from ' . $publicUrl);
            $this->assertSame($location, ProbeRedirect::target($location, $publicUrl), $location . ' from ' . $publicUrl);
        }
    }

    #[Test]
    public function takesTheConsoleProbesParameterOutOfTheQueryAlone(): void
    {
        $this->assertSame([
            'https://www.example.jp/anpi/install/probe/0123abcd#top',
            'https://www.example.jp/anpi/install/probe/0123abcd?lang=ja#top',
            'https://www.example.jp/a&&b/install/probe/0123abcd',
            'https://www.example.jp/anpi/install/probe/0123abcd?lang=ja#frag?',
            'https://example.jp/login?next=/anpi/install/probe/0123abcd',
        ], array_map(ProbeRedirect::withoutProbeQuery(...), [
            'https://www.example.jp/anpi/install/probe/0123abcd?from=console#top',
            'https://www.example.jp/anpi/install/probe/0123abcd?from=console&lang=ja#top',
            'https://www.example.jp/a&&b/install/probe/0123abcd?from=console',
            'https://www.example.jp/anpi/install/probe/0123abcd?lang=ja&from=console#frag?',
            // A login page that keeps where it was asked for, query and all.
            'https://example.jp/login?next=/anpi/install/probe/0123abcd?from=console',
        ]));
    }

    #[Test]
    public function takesTheConsoleProbesParameterOutOfAQueryAfterTheFragmentToo(): void
    {
        // Apache adds the query to a Location that has a fragment (a hash router's #/), and no output may show it.
        $this->assertSame([
            'https://example.jp/#/',
            'https://example.jp/#/login?lang=ja',
        ], array_map(ProbeRedirect::withoutProbeQuery(...), [
            'https://example.jp/#/?from=console',
            'https://example.jp/#/login?from=console&lang=ja',
        ]));
    }
}
