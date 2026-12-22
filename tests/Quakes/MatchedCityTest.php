<?php

declare(strict_types=1);

namespace ReBuji\Tests\Quakes;

use JmaXml\Earthquake\SeismicIntensity;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReBuji\Quakes\MatchedCity;

/**
 * @author shimomo
 */
final class MatchedCityTest extends TestCase
{
    #[Test]
    public function raisesOnlyWhereTheOtherIsStronger(): void
    {
        $raised = MatchedCity::raise(
            [
                self::city('2221300', '4', MatchedCity::BASIS_CITY),
                self::city('2220500', '5-', MatchedCity::BASIS_CITY),
                self::city('2221100', '5+', MatchedCity::BASIS_CITY),
            ],
            [
                self::city('2221300', '6-', MatchedCity::BASIS_AREA),
                self::city('2220500', '5-', MatchedCity::BASIS_AREA),
                self::city('0321000', '5+', MatchedCity::BASIS_CITY),
            ],
        );

        $this->assertSame(
            [
                ['2221300', '6-', MatchedCity::BASIS_AREA],
                // As strong: the contact's own quake keeps its reading.
                ['2220500', '5-', MatchedCity::BASIS_CITY],
                // Not named by the others: as it was, even if weaker than before.
                ['2221100', '5+', MatchedCity::BASIS_CITY],
                ['0321000', '5+', MatchedCity::BASIS_CITY],
            ],
            array_map(static fn(MatchedCity $city): array => [$city->code, $city->intensity, $city->basis], $raised),
        );
    }

    #[Test]
    public function prefersAReadingNotReceivedYetOnATie(): void
    {
        // Not in yet counts as 5弱, the least it may be: stronger than a 4 for sure.
        $this->assertTrue(MatchedCity::raise([self::city('2221300', '4', MatchedCity::BASIS_CITY)], [self::city('2221300', null, MatchedCity::BASIS_CITY, true)])[0]->notYetReceived);
        // The contact's own reading not in yet stays against a 5弱 for sure.
        $this->assertTrue(MatchedCity::raise([self::city('2221300', null, MatchedCity::BASIS_CITY, true)], [self::city('2221300', '5-', MatchedCity::BASIS_CITY)])[0]->notYetReceived);

        // As strong, and only the other is not in yet: it may turn out stronger, so the mail keeps saying so.
        $raised = MatchedCity::raise([self::city('2221300', '5-', MatchedCity::BASIS_CITY)], [self::city('2221300', null, MatchedCity::BASIS_AREA, true)]);

        $this->assertTrue($raised[0]->notYetReceived);
        $this->assertSame(MatchedCity::BASIS_AREA, $raised[0]->basis);
    }

    #[Test]
    public function ordersAReadingNotInYetAtLeastAsFiveLower(): void
    {
        $this->assertSame(SeismicIntensity::FiveLower->rank(), self::city('2221400', null, MatchedCity::BASIS_CITY, true)->priority());
        // 4 confirmed, the other points not in yet: JMA estimates those at 5弱 or more.
        $this->assertSame(SeismicIntensity::FiveLower->rank(), self::city('2221400', '4', MatchedCity::BASIS_CITY, true)->priority());
        $this->assertSame(SeismicIntensity::FiveUpper->rank(), self::city('2221400', '5+', MatchedCity::BASIS_CITY, true)->priority());
        $this->assertSame(SeismicIntensity::Four->rank(), self::city('2221400', '4', MatchedCity::BASIS_CITY)->priority());
    }

    #[Test]
    public function keepsAConfirmedFiveLowerAgainstAFourNotInYet(): void
    {
        // Ties between quakes still go by the reading: "4 or more" must not replace a confirmed 5弱 in the mail.
        $raised = MatchedCity::raise([self::city('2221400', '5-', MatchedCity::BASIS_CITY)], [self::city('2221400', '4', MatchedCity::BASIS_CITY, true)]);

        $this->assertSame('5-', $raised[0]->intensity);
        $this->assertFalse($raised[0]->notYetReceived);
    }

    #[Test]
    public function putsEveryIntensityAheadOfAnAnnouncement(): void
    {
        // An announcement's contacts have priority 0, and the strongest priority is sent first.
        foreach (SeismicIntensity::cases() as $intensity) {
            $this->assertGreaterThan(0, self::city('2221300', $intensity->value, MatchedCity::BASIS_CITY)->priority(), $intensity->name);
        }
    }

    private static function city(string $code, ?string $intensity, string $basis, bool $notYetReceived = false): MatchedCity
    {
        return new MatchedCity($code, '自宅', $code, $intensity, $notYetReceived, $basis);
    }
}
