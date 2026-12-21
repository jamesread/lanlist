<?php

declare(strict_types=1);

namespace Lanlist\Tests\Http;

use Lanlist\Tests\Support\AppTestCase;
use Lanlist\Tests\Support\TestServer;
use Lanlist\Tests\Support\Friendly;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Every misc.php?action=..., on the paths that stop before writing:
 * a guest, a user without the permission, an organizer acting on another organizer's event, bad input.
 *
 * The success paths write to the shared DB, so they are not run over HTTP. When an action moves to
 * a handler (Stage 3), its write path is tested there against a fake DB.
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
        $notLoggedIn = ['error' => 'User is not yet logged in.'];

        $rows = [
            ['toggleEvent&id=' . self::EVENT_UNPUBLISHED, $guest, $login],
            ['toggleEvent&id=' . self::EVENT_UNPUBLISHED, $plain, ['denied' => 'You dont have the TOGGLE_EVENT_PUBLISHED permission.']],

            // cloneEvent and deleteEvent check the organizer without checking login first.
            ['cloneEvent&id=' . self::EVENT_PUBLISHED, $guest, $notLoggedIn],
            ['cloneEvent&id=' . self::EVENT_PUBLISHED, $plain, ['denied' => 'You cannot clone that event, because you are not the organizer.']],
            ['cloneEvent&id=' . self::EVENT_PUBLISHED, $orgUser, ['denied' => 'You cannot clone that event, because you are not the organizer.']],
            ['cloneEvent&id=' . self::MISSING_ID, $plain, ['error' => 'Event not found.']],
            ['cloneEvent', $plain, ['error' => 'Required variable not set.']],
            ['deleteEvent&id=' . self::EVENT_PUBLISHED, $guest, $notLoggedIn],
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
        $r = $this->get('/misc.php?action=' . $query, $user);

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
    }

    public function testEveryActionIsCovered(): void
    {
        preg_match_all("/^\\s*case '([a-zA-Z]+)':/m", (string) file_get_contents(dirname(__DIR__, 2) . '/public/misc.php'), $m);

        $covered = [];
        foreach (self::cases() as [$query]) {
            $covered[] = explode('&', $query)[0];
        }

        $this->assertSame([], array_values(array_diff($m[1], $covered)), 'misc.php actions with no test');
    }
}
