<?php

declare(strict_types=1);

namespace Lanlist\Tests\Unit\Functionality;

use Lanlist\Tests\Support\ActionTestCase;
use libAllure\ElementAutoSelect;
use libAllure\ElementMultiCheck;
use libAllure\ElementRadio;
use libAllure\ElementSelect;

/**
 * XSS fixes: Smarty escapes every {$variable} (escape_html), libAllure elements that print option
 * labels raw are escaped by lanlistRenderFormElement(), and {$x|json nofilter} is safe in <script>.
 */
final class OutputEscapingTest extends ActionTestCase
{
    private const PAYLOAD = '<img src=x onerror=alert(1)>';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $root = dirname(__DIR__, 3) . '/public/includes/';
        require_once $root . 'functionality/csrf.php';
        require_once $root . 'functionality/registration_guard.php';
        require_once $root . 'functionality/email_verification.php';
        require_once $root . 'functionality/form_rendering.php';
        require_once $root . 'classes/FormRegister.php';
    }

    public function testSelectOptionLabelsAreEscaped(): void
    {
        $select = new ElementSelect('venue', 'Venue');
        $select->addOption(self::PAYLOAD, 5);
        $select->addOption('Hall & Co', 6);
        $select->setValue(6);

        $html = lanlistRenderFormElement($select);

        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $html);
        $this->assertStringContainsString('<option value = "6" selected = "selected">Hall &amp; Co</option>', $html, 'selection still works');
        $this->assertSame(self::PAYLOAD, $select->options[5], 'the element itself is not changed');
    }

    public function testStringKeysStaySelected(): void
    {
        $select = new ElementSelect('mode', 'Mode');
        $select->addOption('Always', 'always');
        $select->addOption('Never', 'never');
        $select->setValue('never');

        $this->assertStringContainsString('<option value = "never" selected = "selected">Never</option>', lanlistRenderFormElement($select));
    }

    public function testOtherListElementsAreEscaped(): void
    {
        $radio = new ElementRadio('r', 'R');
        $radio->addOption(self::PAYLOAD, 1);
        $multi = new ElementMultiCheck('m', 'M');
        $multi->addOption(self::PAYLOAD, 1);
        $auto = new ElementAutoSelect('a', 'A', '"><script>');
        $auto->addOption(self::PAYLOAD, 1);

        foreach ([$radio, $multi, $auto] as $element) {
            $html = lanlistRenderFormElement($element);
            $this->assertStringNotContainsString('<img', $html, get_class($element));
            $this->assertStringNotContainsString('<script>', $html, get_class($element));
        }
    }

    public function testJsonForScriptCannotCloseTheScriptElement(): void
    {
        $json = lanlistJsonForScript('</script><script>alert("x")</script> & \'');

        $this->assertStringNotContainsString('<', $json);
        $this->assertStringNotContainsString('>', $json);
        $this->assertStringNotContainsString("'", $json);
        $this->assertSame('</script><script>alert("x")</script> & \'', json_decode($json));
    }

    public function testSmartyEscapesVariablesWhenEscapeHtmlIsOn(): void
    {
        $dir = sys_get_temp_dir() . '/lanlist-escape-' . getmypid();
        @mkdir($dir, 0700, true);
        $smarty = new \Smarty();
        $smarty->setCompileDir($dir);
        $smarty->escape_html = true;
        $smarty->assign('title', self::PAYLOAD);

        $this->assertSame('&lt;img src=x onerror=alert(1)&gt;', $smarty->fetch('string:{$title}'));
        $this->assertSame(self::PAYLOAD, $smarty->fetch('string:{$title nofilter}'));
    }

    public function testModeratorCommentsAreEscapedWithTheirLineBreaksKept(): void
    {
        $smarty = new \Smarty();
        $smarty->escape_html = true;
        $smarty->setTemplateDir(dirname(__DIR__, 3) . '/public/includes/templates/');
        $dir = sys_get_temp_dir() . '/lanlist-escape-' . getmypid();
        @mkdir($dir, 0700, true);
        $smarty->setCompileDir($dir);
        $smarty->registerPlugin('modifier', 'nl2br', 'nl2br');
        $smarty->registerPlugin('modifier', 'count', 'count');
        $smarty->registerPlugin('function', 'csrf', static fn (): string => '<input type="hidden" name="csrf" value="t" />');
        $smarty->registerPlugin('function', 'url', static fn (array $p): string => '/' . $p['to']);
        $smarty->assign('moderatorComments', [['id' => 1, 'authorUsername' => '<b>mod</b>', 'body' => self::PAYLOAD . "\nline two", 'postedAt' => '2026-12-27 10:00:00', 'isRead' => false]]);
        $smarty->assign('moderatorCommentsType', 'event');
        $smarty->assign('moderatorCommentsId', 760);

        $html = $smarty->fetch('moderatorComments.tpl');

        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('<b>mod', $html);
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;<br />' . "\nline two", $html);
        $this->assertStringContainsString('<span class = "moderator-comment-new">new</span>', $html);

        $smarty->assign('comments', [['id' => 1, 'authorUsername' => 'mod', 'body' => self::PAYLOAD, 'postedAt' => '2026-12-27 10:00:00', 'isRead' => false,
            'entityType' => 'organizer', 'entityId' => 319, 'entityTitle' => '<i>LAN</i>', 'url' => '/organizers/319#moderator-comments']]);
        $smarty->assign('showAll', false);
        $smarty->assign('unreadCount', 1);
        $smarty->assign('nextBefore', null);
        $inbox = $smarty->fetch('moderatorInbox.tpl');

        $this->assertStringNotContainsString('<img', $inbox);
        $this->assertStringNotContainsString('<i>LAN', $inbox);
        $this->assertStringContainsString('&lt;i&gt;LAN&lt;/i&gt;', $inbox);
        $this->assertStringContainsString('Mark all read', $inbox);
    }

    public function testClaimInvitationsEscapeWhatCrawlersFound(): void
    {
        $smarty = new \Smarty();
        $smarty->escape_html = true;
        $smarty->setTemplateDir(dirname(__DIR__, 3) . '/public/includes/templates/');
        $dir = sys_get_temp_dir() . '/lanlist-escape-' . getmypid();
        @mkdir($dir, 0700, true);
        $smarty->setCompileDir($dir);
        foreach (['siteBaseUrl' => 'https://lanlist.info', 'siteTitle' => 'lanlist.info', 'organizerTitle' => self::PAYLOAD,
            'organizerUrl' => 'https://lanlist.info/organizers/1', 'sourceUrl' => 'https://x.lan/"><script>', 'claimUrl' => 'https://lanlist.info/claim?t=a',
            'unsubscribeUrl' => 'https://lanlist.info/unsubscribe?t=a', 'privacyUrl' => 'https://lanlist.info/privacy.php'] as $name => $value) {
            $smarty->assign($name, $value);
        }

        $html = $smarty->fetch('email.claimListing.tpl');

        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('"><script>', $html);
        $this->assertStringContainsString('we found this address' . "\n" . 'on <a href="https://x.lan/&quot;&gt;&lt;script&gt;"', $html, 'says where the address came from');
        $this->assertStringContainsString('<a href="https://lanlist.info/unsubscribe?t=a">Unsubscribe</a>', $html);

        $smarty->assign('sourceUrl', null);
        $this->assertStringContainsString('through our volunteer moderators', $smarty->fetch('email.claimListing.tpl'));
    }

    public function testCommonTurnsOnEscapeHtml(): void
    {
        $common = (string) file_get_contents(dirname(__DIR__, 3) . '/public/includes/common.php');

        $this->assertMatchesRegularExpression('/\$tpl->escape_html\s*=\s*true;/', $common);
    }

    public function testUsernamesCannotContainMarkup(): void
    {
        foreach (['James', 'Fake LAN crew', 'me@example.com', 'a.b_c-d'] as $ok) {
            $this->assertSame(1, preg_match(LANLIST_USERNAME_PATTERN, $ok), $ok);
        }
        foreach (['<svg/onload=alert(1)>', 'a"b', "o'neil", 'x&y', ' leading', '-dash'] as $bad) {
            $this->assertSame(0, preg_match(LANLIST_USERNAME_PATTERN, $bad), $bad);
        }
    }
}
