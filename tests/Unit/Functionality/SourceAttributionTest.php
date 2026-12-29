<?php

declare(strict_types=1);

namespace Lanlist\Tests\Unit\Functionality;

use Lanlist\Tests\Support\ActionTestCase;

/** The "Source:" line on event and organizer pages (lpps_provenance.php, sourceAttribution.tpl). */
final class SourceAttributionTest extends ActionTestCase
{
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        require_once dirname(__DIR__, 3) . '/public/includes/functionality/lpps_provenance.php';
    }

    private function render(array $source): string
    {
        $dir = sys_get_temp_dir() . '/lanlist-smarty-' . getmypid();
        @mkdir($dir, 0700, true);
        $smarty = new \Smarty();
        $smarty->setCompileDir($dir);
        $smarty->setTemplateDir(dirname(__DIR__, 3) . '/public/includes/templates');
        $smarty->escape_html = true;
        $smarty->assign('source', $source);

        return (string) preg_replace('/\s+/', ' ', $smarty->fetch('sourceAttribution.tpl'));
    }

    public function testSourcesAndTheirLabels(): void
    {
        $this->db->on('/FROM syndication_peers/', [['publisherId' => 'lan.party', 'name' => 'LAN.party']]);

        $this->assertSame(
            ['type' => 'manual', 'label' => 'lanlist.info', 'url' => null, 'termsUrl' => null, 'via' => ''],
            lanlistSourceAttribution(['sourceType' => 'manual'])
        );

        $feed = lanlistSourceAttribution([
            'sourceType' => 'organizer_feed', 'sourcePublisherId' => 'pixelpit.example.org',
            'sourceUrl' => 'https://pixelpit.example.org/lpps.json', 'sourceVia' => '[]',
        ]);
        $this->assertSame("the organizer's own LPPS feed (pixelpit.example.org)", $feed['label']);
        $this->assertSame('https://pixelpit.example.org/lpps.json', $feed['url']);

        $peer = lanlistSourceAttribution([
            'sourceType' => 'peer', 'sourcePublisherId' => 'rheinland.example.de', 'sourceUrl' => 'javascript:alert(1)',
            'sourceTermsUrl' => 'https://rheinland.example.de/terms', 'sourceVia' => '["lan.party"]',
        ]);
        $this->assertSame(['type' => 'peer', 'label' => 'rheinland.example.de', 'url' => null, 'termsUrl' => 'https://rheinland.example.de/terms', 'via' => 'LAN.party'], $peer);

        $html = $this->render($peer);
        $this->assertStringContainsString('<strong>Source: </strong> rheinland.example.de (via LAN.party)', $html);
        $this->assertStringContainsString('<a href = "https://rheinland.example.de/terms" rel = "nofollow noopener" target = "_blank">terms and credit</a>', $html);
    }

    public function testLabelsAreEscaped(): void
    {
        $html = $this->render(['type' => 'peer', 'label' => '<b>x</b>', 'url' => null, 'termsUrl' => null, 'via' => '<i>y</i>']);

        $this->assertStringContainsString('&lt;b&gt;x&lt;/b&gt; (via &lt;i&gt;y&lt;/i&gt;)', $html);
    }
}
