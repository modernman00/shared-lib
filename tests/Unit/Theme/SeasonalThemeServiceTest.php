<?php

declare(strict_types=1);

namespace Tests\Unit\Theme;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Src\Theme\SeasonalThemeRenderer;
use Src\Theme\SeasonalThemeService;

final class SeasonalThemeServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        SeasonalThemeService::clearCache();
    }

    protected function tearDown(): void
    {
        unset($_GET['seasonal_preview']);
        SeasonalThemeService::clearCache();
        parent::tearDown();
    }

    public function testStandardThemeOnNonFestivalDate(): void
    {
        $res = SeasonalThemeService::resolve(new DateTimeImmutable('2026-08-12 12:00:00'), null, 'familyplatform');
        $this->assertSame(SeasonalThemeService::MODE_STANDARD, $res['mode']);
        $this->assertFalse($res['is_active']);
        $this->assertSame('none', $res['particle_mode']);
    }

    public function testChristmasWindowAndPerAppProfiles(): void
    {
        $dec25 = new DateTimeImmutable('2026-12-25 12:00:00');

        $fp = SeasonalThemeService::resolve($dec25, null, 'familyplatform');
        $this->assertSame('christmas', $fp['mode']);
        $this->assertTrue($fp['fairy_lights']);
        $this->assertSame(1.0, $fp['particle_density_scale']);
        $this->assertSame('familyPlatform_', $fp['storage_prefix']);
        $this->assertNull($fp['cta_href']);

        $pp = SeasonalThemeService::resolve($dec25, null, 'partyplatform');
        $this->assertSame('christmas', $pp['mode']);
        $this->assertTrue($pp['fairy_lights']);
        $this->assertSame('partyplatform_', $pp['storage_prefix']);
        $this->assertSame('full', $pp['intensity']);

        $id = SeasonalThemeService::resolve($dec25, null, 'idecide');
        $this->assertSame('christmas', $id['mode']);
        $this->assertFalse($id['fairy_lights']);
        $this->assertSame('/christmas', $id['cta_href']);
        $this->assertSame('Festive Hub', $id['cta_label']);
        $this->assertSame('balanced', $id['intensity']);

        $ia = SeasonalThemeService::resolve($dec25, null, 'iaccount');
        $this->assertSame('christmas', $ia['mode']);
        $this->assertFalse($ia['fairy_lights']);
        $this->assertSame('refined', $ia['intensity']);
        $this->assertSame(0.4, $ia['particle_density_scale']);

        $lef = SeasonalThemeService::resolve($dec25, null, 'loaneasyfinance');
        $this->assertSame('christmas', $lef['mode']);
        $this->assertFalse($lef['fairy_lights']);
        $this->assertSame('subtle', $lef['intensity']);
        $this->assertSame(0.32, $lef['particle_density_scale']);
    }

    public function testAllTenFestivalsAndFintechFiltering(): void
    {
        $val = new DateTimeImmutable('2026-02-14 12:00:00');
        $mom = new DateTimeImmutable('2026-03-15 12:00:00');
        $dad = new DateTimeImmutable('2026-06-21 12:00:00');
        $diwali = new DateTimeImmutable('2026-11-08 12:00:00');
        $eidFitr = new DateTimeImmutable('2026-03-20 12:00:00');
        $easter = new DateTimeImmutable('2026-04-05 12:00:00');
        $lny = new DateTimeImmutable('2026-02-17 12:00:00');

        foreach (['familyplatform', 'partyplatform', 'idecide'] as $app) {
            $this->assertSame(SeasonalThemeService::MODE_VALENTINES, SeasonalThemeService::resolve($val, null, $app)['mode']);
            $this->assertSame(SeasonalThemeService::MODE_MOTHERS_DAY, SeasonalThemeService::resolve($mom, null, $app)['mode']);
            $this->assertSame(SeasonalThemeService::MODE_FATHERS_DAY, SeasonalThemeService::resolve($dad, null, $app)['mode']);
        }

        foreach (['iaccount', 'loaneasyfinance'] as $fintech) {
            $this->assertFalse(SeasonalThemeService::resolve($val, null, $fintech)['is_active']);
            $this->assertFalse(SeasonalThemeService::resolve($mom, null, $fintech)['is_active']);
            $this->assertFalse(SeasonalThemeService::resolve($dad, null, $fintech)['is_active']);

            $this->assertSame(SeasonalThemeService::MODE_LUNAR_NEW_YEAR, SeasonalThemeService::resolve($lny, null, $fintech)['mode']);
            $this->assertSame(SeasonalThemeService::MODE_EID_FITR, SeasonalThemeService::resolve($eidFitr, null, $fintech)['mode']);
            $this->assertSame(SeasonalThemeService::MODE_EASTER, SeasonalThemeService::resolve($easter, null, $fintech)['mode']);
            $this->assertSame(SeasonalThemeService::MODE_DIWALI, SeasonalThemeService::resolve($diwali, null, $fintech)['mode']);
        }
    }

    public function testPrecedenceAndDualEidOccurrenceIn2033(): void
    {
        $dec23 = SeasonalThemeService::resolve(new DateTimeImmutable('2033-12-23 12:00:00'), null, 'familyplatform');
        $this->assertSame(SeasonalThemeService::MODE_CHRISTMAS, $dec23['mode']);

        $jan2 = SeasonalThemeService::resolve(new DateTimeImmutable('2033-01-02 12:00:00'), null, 'iaccount');
        $this->assertSame(SeasonalThemeService::MODE_NEW_YEAR, $jan2['mode']);

        $jan3 = SeasonalThemeService::resolve(new DateTimeImmutable('2033-01-03 12:00:00'), null, 'iaccount');
        $this->assertSame(SeasonalThemeService::MODE_EID_FITR, $jan3['mode']);
    }

    public function testQueryPreviewIsBlockedInProductionAndAllowedInLocal(): void
    {
        $origEnv = $_ENV['APP_ENV'] ?? null;
        $_GET['seasonal_preview'] = 'diwali';

        $_ENV['APP_ENV'] = 'production';
        $prodRes = SeasonalThemeService::resolve(new DateTimeImmutable('2026-08-12 12:00:00'), null, 'partyplatform');
        $this->assertSame(SeasonalThemeService::MODE_STANDARD, $prodRes['mode']);
        $this->assertFalse($prodRes['is_preview']);

        $_ENV['APP_ENV'] = 'local';
        $localRes = SeasonalThemeService::resolve(new DateTimeImmutable('2026-08-12 12:00:00'), null, 'partyplatform');
        $this->assertSame(SeasonalThemeService::MODE_DIWALI, $localRes['mode']);
        $this->assertTrue($localRes['is_preview']);

        if ($origEnv === null) {
            unset($_ENV['APP_ENV']);
        } else {
            $_ENV['APP_ENV'] = $origEnv;
        }
    }

    public function testRendererOutputsEmptyOffSeasonAndSuppressesRegulatedRoutes(): void
    {
        $offSeason = new DateTimeImmutable('2026-08-12 12:00:00');
        $this->assertSame('', SeasonalThemeRenderer::head('partyplatform', 'abc12345', ['now' => $offSeason]));
        $this->assertSame('', SeasonalThemeRenderer::chrome('partyplatform', 'abc12345', ['now' => $offSeason]));

        $xmas = new DateTimeImmutable('2026-12-25 12:00:00');
        $this->assertSame('', SeasonalThemeRenderer::head('loaneasyfinance', 'abc12345', [
            'now' => $xmas,
            'request_uri' => '/application?step=2',
        ]));
        $this->assertSame('', SeasonalThemeRenderer::chrome('loaneasyfinance', 'abc12345', [
            'now' => $xmas,
            'request_uri' => '/pre-contract',
        ]));
        $this->assertSame('', SeasonalThemeRenderer::chrome('iaccount', 'abc12345', [
            'now' => $xmas,
            'request_uri' => '/reports/monthly-dossier',
        ]));

        // Public LoanEasyFinance landing gets ribbon + subtle canvas without fairy lights
        $lefHead = SeasonalThemeRenderer::head('loaneasyfinance', 'NonceVal123', [
            'now' => $xmas,
            'request_uri' => '/',
        ]);
        $this->assertStringNotContainsString('onload=', $lefHead);
        $this->assertStringContainsString('nonce="NonceVal123"', $lefHead);
        $this->assertStringContainsString('seasonal-themes.css', $lefHead);

        $lefChrome = SeasonalThemeRenderer::chrome('loaneasyfinance', 'NonceVal123', [
            'now' => $xmas,
            'request_uri' => '/',
        ]);
        $this->assertStringContainsString('id="seasonalAmbientCanvas"', $lefChrome);
        $this->assertStringNotContainsString('seasonal-fairy-lights', $lefChrome);
        $this->assertStringContainsString('Switch back to standard LoanEasy Finance colours', $lefChrome);

        // Customer non-public LoanEasyFinance page keeps ribbon but disables particles
        $lefCustomerChrome = SeasonalThemeRenderer::chrome('loaneasyfinance', 'NonceVal123', [
            'now' => $xmas,
            'request_uri' => '/customer/dashboard',
        ]);
        $this->assertStringNotContainsString('id="seasonalAmbientCanvas"', $lefCustomerChrome);
        $this->assertStringContainsString('id="seasonalRibbonWrap"', $lefCustomerChrome);

        // iDecide includes Festive Hub link on Christmas
        $idecideChrome = SeasonalThemeRenderer::chrome('idecide', 'NonceVal123', [
            'now' => $xmas,
            'request_uri' => '/',
        ]);
        $this->assertStringContainsString('href="/christmas"', $idecideChrome);
        $this->assertStringContainsString('Festive Hub', $idecideChrome);
    }

    public function testRendererRunsWithoutWarningsWhenOptionsAreEmpty(): void
    {
        $origEnv = $_ENV['APP_ENV'] ?? null;
        $origUri = $_SERVER['REQUEST_URI'] ?? null;
        $_ENV['APP_ENV'] = 'local';
        $_GET['seasonal_preview'] = 'christmas';
        $_SERVER['REQUEST_URI'] = '/';

        $warnings = [];
        set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
            $warnings[] = $message;
            return true;
        });

        try {
            $head = SeasonalThemeRenderer::head('loaneasyfinance', 'NonceVal123');
            $chrome = SeasonalThemeRenderer::chrome('loaneasyfinance', 'NonceVal123');
        } finally {
            restore_error_handler();
            if ($origEnv === null) {
                unset($_ENV['APP_ENV']);
            } else {
                $_ENV['APP_ENV'] = $origEnv;
            }
            if ($origUri === null) {
                unset($_SERVER['REQUEST_URI']);
            } else {
                $_SERVER['REQUEST_URI'] = $origUri;
            }
        }

        $this->assertSame([], $warnings);
        $this->assertStringContainsString('seasonal-themes.css', $head);
        $this->assertStringContainsString('id="seasonalRibbonWrap"', $chrome);
    }
}
