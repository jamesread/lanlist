<?php

declare(strict_types=1);

namespace Lanlist\Tests\Unit;

use Lanlist\Routing\Urls;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UrlsTest extends TestCase
{
    /** @return iterable<string, array{string, array<string, mixed>, string, string}> name, params, legacy, friendly */
    public static function links(): iterable
    {
        yield 'home' => ['home', [], 'index.php', '/'];
        yield 'map' => ['map', [], 'eventsMap.php', '/'];
        yield 'events' => ['events', [], 'eventsList.php', '/events'];
        yield 'events by mode' => ['events', ['mode' => 'past'], 'eventsList.php?mode=past', '/events?mode=past'];
        yield 'events in a country' => ['events', ['mode' => 'country', 'country' => 'United Kingdom'], 'eventsList.php?mode=country&country=United%20Kingdom', '/events/country/united-kingdom'];
        yield 'country index' => ['events', ['mode' => 'country'], 'eventsList.php?mode=country', '/events?mode=country'];
        yield 'content page' => ['linkUs', [], 'linkus.php', '/link-us'];
        yield 'event' => ['event', ['id' => 778, 'title' => 'EPIC50'], 'viewEvent.php?id=778', '/events/778-epic50'];
        yield 'event, no title' => ['event', ['id' => 778], 'viewEvent.php?id=778', '/events/778'];
        yield 'event, title with no letters' => ['event', ['id' => 778, 'title' => '!!!'], 'viewEvent.php?id=778', '/events/778'];
        yield 'event id as string' => ['event', ['id' => '778'], 'viewEvent.php?id=778', '/events/778'];
        yield 'organizers' => ['organizers', [], 'listOrganizers.php', '/organizers'];
        yield 'organizer' => ['organizer', ['id' => 328, 'title' => 'The Basement LAN'], 'viewOrganizer.php?id=328', '/organizers/328-the-basement-lan'];
        yield 'venues' => ['venues', ['country' => 'Côte d\'Ivoire'], 'listVenues.php?country=C%C3%B4te%20d%27Ivoire', '/venues?country=C%C3%B4te%20d%27Ivoire'];
        yield 'venue ignores title' => ['venue', ['id' => 277, 'title' => 'Hall'], 'viewVenue.php?id=277', '/venues/277'];
        yield 'user' => ['user', ['id' => 562], 'viewUser.php?id=562', '/users/562'];
        yield 'login' => ['login', ['formLogin-username' => 'a b&c'], 'login.php?formLogin-username=a%20b%26c', '/login?formLogin-username=a%20b%26c'];
        yield 'verify email' => ['verifyEmail', ['code' => 'abc123'], 'verifyEmail.php?code=abc123', '/verify-email?code=abc123'];
        yield 'moderation' => ['moderation', [], 'siteChecks.php', '/moderation'];
        yield 'moderation random, action param' => ['moderation.random', ['stale' => 5], 'moderation-rando.php?stale=5', '/moderation/random?stale=5'];
        yield 'null and empty params dropped' => ['events', ['mode' => null, 'country' => ''], 'eventsList.php', '/events'];

        // API actions: the /api/v1/ path, or the shim that serves the same action.
        yield 'api publish' => ['api.event.publish', ['id' => 5], 'misc.php?action=toggleEvent&id=5', '/api/v1/events/5/publish'];
        yield 'api publish, JSON' => ['api.event.publish.json', ['id' => 5], 'json/setEventPublished.php?id=5', '/api/v1/events/5/publish'];
        yield 'api delete event' => ['api.event.delete', ['id' => 5], 'misc.php?action=deleteEvent&id=5', '/api/v1/events/5'];
        yield 'api favicon fetch' => ['api.organizer.faviconFetch', ['id' => 9], 'misc.php?action=enqueueOrganizerFaviconFetch&id=9', '/api/v1/organizers/9/favicon-fetch'];
        yield 'api mark stale' => ['api.organizer.stale', ['id' => 9], 'misc.php?action=markOrganizerStale&id=9', '/api/v1/organizers/9/stale'];
        yield 'api mark inactive' => ['api.organizer.inactive', ['id' => 9], 'misc.php?action=markOrganizerInactive&id=9', '/api/v1/organizers/9/inactive'];
        yield 'api mark active' => ['api.organizer.active', ['id' => 9], 'misc.php?action=markOrganizerActive&id=9', '/api/v1/organizers/9/active'];
        yield 'api banner' => ['api.organizer.banner', ['id' => 9], 'misc.php?action=uploadOrganizerBanner&id=9', '/api/v1/organizers/9/banner'];
        yield 'api retry email' => ['api.emailOutbox.retry', ['id' => 3], 'misc.php?action=retryEmailOutbox&id=3', '/api/v1/email-outbox/3/retry'];
        yield 'api inline edit' => ['api.inlineEdit', [], 'json/inlineEdit.php', '/api/v1/inline-edit'];
        yield 'api events feed' => ['api.events', ['format' => 'ical', 'serial' => '20110628'], 'api.php?function=events&format=ical&serial=20110628', '/api/v1/events.ical?serial=20110628'];
        yield 'api logs' => ['api.logs', ['format' => 'csv'], 'api.php?function=logs&format=csv', '/api/v1/logs.csv'];
    }

    /** @param array<string, mixed> $params */
    #[DataProvider('links')]
    public function testLinks(string $name, array $params, string $legacy, string $friendly): void
    {
        $this->assertSame($legacy, Urls::to($name, $params, false));
        $this->assertSame($friendly, Urls::to($name, $params, true));
    }

    public function testAbsolute(): void
    {
        $this->assertSame('https://lanlist.info/events/1-x', Urls::absolute('https://lanlist.info/', 'event', ['id' => 1, 'title' => 'X'], true));
        $this->assertSame('https://lanlist.info/viewEvent.php?id=1', Urls::absolute('https://lanlist.info', 'event', ['id' => 1], false));
        $this->assertSame('https://lanlist.info/', Urls::absolute('https://lanlist.info', 'home', [], true));
    }

    public function testUnknownPage(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Urls::to('nope');
    }

    public function testModeComesFromTheRequest(): void
    {
        // The test process is the CLI, with no FRIENDLY_URLS in config: old URLs.
        $this->assertFalse(Urls::friendly());

        Urls::force(true);
        try {
            $this->assertSame('/events', Urls::to('events'));
        } finally {
            Urls::force(null);
        }

        $this->assertSame('eventsList.php', Urls::to('events'));
    }

    public function testBaseHrefOnlyOnNestedFriendlyUrls(): void
    {
        Urls::force(true);
        try {
            $this->assertTrue(Urls::needsBaseHref('/events/778-x?a=1'));
            $this->assertTrue(Urls::needsBaseHref('/users/562'));
            $this->assertFalse(Urls::needsBaseHref('/events?mode=past'));
            $this->assertFalse(Urls::needsBaseHref('/events/'));
            $this->assertFalse(Urls::needsBaseHref('/formHandler.php?formClazz=FormNewEvent'));
            $this->assertFalse(Urls::needsBaseHref('/'));
        } finally {
            Urls::force(null);
        }

        $this->assertFalse(Urls::needsBaseHref('/events/778-x'), 'never without friendly URLs');
    }

    /** @return iterable<string, array{string, string}> */
    public static function slugs(): iterable
    {
        yield 'plain' => ['Some LAN Party 2026', 'some-lan-party-2026'];
        yield 'punctuation' => ['EPIC.LAN - EPIC50!', 'epic-lan-epic50'];
        yield 'accents' => ['Ça Lan à Zürich', 'ca-lan-a-zurich'];
        yield 'entities and tags' => ['<b>Tom &amp; Jerry&#39;s</b> LAN', 'tom-jerry-s-lan'];
        yield 'non-latin' => ['ЛАН Москва', 'lan-moskva'];
        yield 'nothing usable' => ['★★★', ''];
        yield 'long, cut at a word' => [str_repeat('word ', 20), rtrim(str_repeat('word-', 12), '-')];
        yield 'long single word' => [str_repeat('a', 80), str_repeat('a', 60)];
    }

    #[DataProvider('slugs')]
    public function testSlug(string $title, string $slug): void
    {
        $this->assertSame($slug, Urls::slug($title));
        $this->assertLessThanOrEqual(60, strlen(Urls::slug($title)));
    }

    /** @return iterable<string, array{string, array<string, mixed>, ?string}> */
    public static function legacy(): iterable
    {
        yield 'index' => ['/index.php', [], '/'];
        yield 'map' => ['eventsMap.php', [], '/'];
        yield 'list with params' => ['/eventsList.php', ['mode' => 'country', 'country' => 'France', 'x' => '1'], '/events/country/france?x=1'];
        yield 'event' => ['/viewEvent.php', ['id' => '778'], '/events/778'];
        yield 'event, other params kept' => ['/viewEvent.php', ['id' => '778', 'x' => '1'], '/events/778?x=1'];
        yield 'event, bad id' => ['/viewEvent.php', ['id' => 'abc'], null];
        yield 'event, zero id' => ['/viewEvent.php', ['id' => '0'], null];
        yield 'event, no id' => ['/viewEvent.php', [], null];
        yield 'event, array id' => ['/viewEvent.php', ['id' => ['1']], null];
        yield 'array param dropped' => ['/eventsList.php', ['mode' => ['x']], '/events'];
        yield 'login' => ['login.php', ['formLogin-username' => 'pleb'], '/login?formLogin-username=pleb'];
        yield 'moderation' => ['siteChecks.php', [], '/moderation'];
        yield 'moderation random' => ['/moderation-rando.php', ['updateLastChecked' => '9'], '/moderation/random?updateLastChecked=9'];
        yield 'content page' => ['/contact.php', [], '/contact'];
        yield 'page without one' => ['/account.php', [], null];
        yield 'json endpoint' => ['/json/inlineEdit.php', [], null];
    }

    /** @param array<string, mixed> $params */
    #[DataProvider('legacy')]
    public function testFromLegacy(string $script, array $params, ?string $friendly): void
    {
        $this->assertSame($friendly, Urls::fromLegacy($script, $params));
    }
}
