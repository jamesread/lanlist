<?php

declare(strict_types=1);

namespace Lanlist\Tests\Http;

use Lanlist\Tests\Support\AppTestCase;
use Lanlist\Tests\Support\TestServer;
use Lanlist\Tests\Support\Friendly;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Every misc.php?action=... (a shim for /api/v1/, see ApiV1Test), on the paths that stop before
 * writing: a guest, a user without the permission, an organizer acting on another organizer's
 * event, bad input. Guests are sent to log in; users POST with the CSRF token (a GET only shows a
 * confirm button, see testGetOnlyShowsAConfirmButton). Each use is logged.
 *
 * The success paths write to the shared DB, so they are not run over HTTP: their write paths are
 * tested against a fake DB in tests/Unit/Api.
 */
final class MiscActionsTest extends AppTestCase
{
    /** @return iterable<string, array{string, ?string, array<string, string>}> */
    public static function cases(): iterable
    {
        $guest = null;
        $plain = self::PLAIN_USER;
        $orgUser = self::ORGANIZER_USER;
        $login = ['redirect' => 'login.php'];

        $rows = [
            ['toggleEvent&id=' . self::EVENT_UNPUBLISHED, $guest, $login],
            ['toggleEvent&id=' . self::EVENT_UNPUBLISHED, $plain, ['denied' => 'You dont have the TOGGLE_EVENT_PUBLISHED permission.']],

            ['cloneEvent&id=' . self::EVENT_PUBLISHED, $guest, $login],
            ['cloneEvent&id=' . self::EVENT_PUBLISHED, $plain, ['denied' => 'You cannot clone that event, because you are not the organizer.']],
            ['cloneEvent&id=' . self::EVENT_PUBLISHED, $orgUser, ['denied' => 'You cannot clone that event, because you are not the organizer.']],
            ['cloneEvent&id=' . self::MISSING_ID, $plain, ['error' => 'Event not found.']],
            ['cloneEvent', $plain, ['error' => 'Required variable not set.']],
            ['deleteEvent&id=' . self::EVENT_PUBLISHED, $guest, $login],
            ['deleteEvent&id=' . self::EVENT_PUBLISHED, $plain, ['denied' => 'You cannot delete that event, because you are not the organizer.']],
            ['deleteEvent&id=' . self::EVENT_PUBLISHED, $orgUser, ['denied' => 'You cannot delete that event, because you are not the organizer.']],
            ['deleteEvent&id=' . self::MISSING_ID, $plain, ['error' => 'Event not found.']],

            ['deleteOrganizer&id=' . self::ORGANIZER_ID, $guest, $login],
            ['deleteOrganizer&id=' . self::ORGANIZER_ID, $plain, ['denied' => 'You dont have the DELETE_ORGANIZER permission.']],
            ['updateOrganizerLastChecked&id=' . self::ORGANIZER_ID, $guest, $login],
            ['updateOrganizerLastChecked&id=' . self::ORGANIZER_ID, $plain, ['denied' => 'You dont have the MODERATOR permission.']],
            ['markTicketsNotReleased&id=' . self::EVENT_PUBLISHED, $guest, $login],
            ['markTicketsNotReleased&id=' . self::EVENT_PUBLISHED . '&return=event', $plain, ['denied' => 'You dont have the MODERATOR permission.']],
            ['enqueueOrganizerFaviconFetch&organizerId=' . self::ORGANIZER_ID, $guest, $login],
            ['enqueueOrganizerFaviconFetch&organizerId=' . self::ORGANIZER_ID, $plain, ['denied' => 'You dont have the MODERATOR permission.']],
            ['markOrganizerStale&id=' . self::ORGANIZER_ID, $guest, $login],
            ['markOrganizerStale&id=' . self::ORGANIZER_ID, $plain, ['denied' => 'You dont have the MODERATOR permission.']],
            ['markOrganizerInactive&id=' . self::ORGANIZER_ID, $guest, $login],
            ['markOrganizerActive&id=' . self::ORGANIZER_ID, $guest, $login],
            ['uploadOrganizerBanner&id=' . self::ORGANIZER_ID, $guest, $login],
            ['retryEmailOutbox&id=' . self::MISSING_ID, $guest, $login],
            ['retryEmailOutbox&id=' . self::MISSING_ID, $plain, ['denied' => 'You dont have the SCHEDULER_LIST permission.']],
            ['abandonAsyncJob&id=' . self::MISSING_ID, $guest, $login],
            ['abandonAsyncJob&id=' . self::MISSING_ID, $plain, ['denied' => 'You dont have the SCHEDULER_LIST permission.']],
        ];

        foreach ($rows as $row) {
            yield $row[0] . ' as ' . ($row[1] ?? 'guest') => $row;
        }
    }

    /** @param array<string, string> $expect */
    #[DataProvider('cases')]
    public function testActionStopsBeforeWriting(string $query, ?string $user, array $expect): void
    {
        if ($user === null) {
            $method = 'GET';
            $r = $this->get('/misc.php?action=' . $query, $user);
        } else {
            $method = 'POST';
            $session = $this->csrfHeaders();
            $r = $this->post('/misc.php?action=' . $query, ['csrfToken' => $session['X-CSRF-Token']], $user, ['Cookie' => $session['Cookie']]);
        }

        $this->assertSame(200, $r->status);

        if (isset($expect['redirect'])) {
            $this->assertSame(TestServer::usesRouter() ? Friendly::legacyToFriendly($expect['redirect']) : $expect['redirect'], $r->metaRefreshUrl());
            $this->assertStringContainsString('You need to login to access this part of the site.', $r->body);
        }

        if (isset($expect['denied'])) {
            $this->assertStringContainsString('Something went wrong while handling your request.', $r->body);
            $this->assertSimpleFatalError($expect['denied']);
        }

        if (isset($expect['error'])) {
            $this->assertAppErrorContains($expect['error']);
        }

        // Nothing was audited and nothing was mailed: the action did not happen.
        $this->assertSame([], array_values(array_filter($this->appLog(), static fn (array $e): bool => $e['priority'] === 'AUDIT')));
        $this->assertSame([], $this->sentMail());

        // The use of the old URL was logged, so the shim can be removed once nothing uses it.
        $this->assertAppLogContains('Legacy misc.php?action=' . explode('&', $query)[0] . ' (' . $method . ') used by ' . ($user ?? 'a guest'));
    }

    /** The site's own forms POST to misc.php (until nginx uses the router): they need the CSRF token. */
    public function testPostNeedsCsrfToken(): void
    {
        $query = '?action=deleteEvent&id=' . self::EVENT_PUBLISHED;

        $r = $this->post('/misc.php' . $query, [], self::ADMIN);
        $this->assertSame(403, $r->status);
        $this->assertStringContainsString('missing or invalid security token', $r->body);
        $this->assertSame([], array_values(array_filter($this->appLog(), static fn (array $e): bool => $e['priority'] === 'AUDIT')));

        // With the token it runs: a plain user is refused by the action itself.
        $session = $this->csrfHeaders();
        $r = $this->post('/misc.php' . $query, ['csrfToken' => $session['X-CSRF-Token']], self::PLAIN_USER, ['Cookie' => $session['Cookie']]);
        $this->assertSame(200, $r->status);
        $this->assertSimpleFatalError('You cannot delete that event, because you are not the organizer.');
    }

    /** Old links (the newsletter's "mark tickets not yet released") show a button instead of acting. */
    public function testGetOnlyShowsAConfirmButton(): void
    {
        $query = '/misc.php?action=deleteEvent&id=' . self::EVENT_PUBLISHED;
        $r = $this->get($query, self::ADMIN);

        $this->assertSame(200, $r->status);
        $this->assertStringContainsString('<button type="submit" class="link-button">Delete this event</button>', $r->body);
        $this->assertStringContainsString('action="misc.php?action=deleteEvent&amp;id=' . self::EVENT_PUBLISHED . '"', $r->body);
        $this->assertMatchesRegularExpression('/name="csrfToken" value="[0-9a-f]{64}"/', $r->body);
        $this->assertSame([], array_values(array_filter($this->appLog(), static fn (array $e): bool => $e['priority'] === 'AUDIT')));
        $this->assertSame([], $this->appErrors());
    }

    public function testEveryActionIsCovered(): void
    {
        preg_match_all("/^\\s*'([a-zA-Z]+)' => static fn/m", (string) file_get_contents(dirname(__DIR__, 2) . '/public/misc.php'), $m);

        $covered = [];
        foreach (self::cases() as [$query]) {
            $covered[] = explode('&', $query)[0];
        }

        $this->assertSame([], array_values(array_diff($m[1], $covered)), 'misc.php actions with no test');
    }
}
