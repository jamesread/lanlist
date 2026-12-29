<?php

declare(strict_types=1);

namespace Lanlist\Tests\Unit\Functionality;

use PHPUnit\Framework\TestCase;

/** Every country we know the ISO code of gets a flag emoji; anything else gets none. */
final class CountryFlagTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__, 3) . '/public/includes/functionality/countries.php';
    }

    public function testFlagsAreTheIsoCodeInRegionalIndicatorLetters(): void
    {
        $this->assertSame('&#127468;&#127463;', getCountryFlagHtml('United Kingdom'));
        $this->assertSame('&#127477;&#127472;', getCountryFlagHtml('Pakistan'));
        $this->assertSame('&#127470;&#127475;', getCountryFlagHtml('India'));
        $this->assertSame('&#127463;&#127479;', getCountryFlagHtml('Brazil'));
    }

    public function testEveryKnownCountryHasAFlag(): void
    {
        foreach (array_keys(LANLIST_COUNTRY_ISO_CODES) as $country) {
            $this->assertMatchesRegularExpression('/^&#\d{6};&#\d{6};$/', getCountryFlagHtml($country), $country);
        }
    }

    public function testUnknownCountriesHaveNoFlag(): void
    {
        $this->assertSame('', getCountryFlagHtml('Unknown'));
        $this->assertSame('', getCountryFlagHtml('Narnia'));
        $this->assertSame('', getCountryFlagHtml(''));
    }
}
