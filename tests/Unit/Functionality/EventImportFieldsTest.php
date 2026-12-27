<?php

declare(strict_types=1);

namespace Lanlist\Tests\Unit\Functionality;

use Lanlist\Api\V1\DuplicatesController;
use PHPUnit\Framework\TestCase;

/** Date precision, venue time zones, verification outcomes and duplicate name matching. */
final class EventImportFieldsTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        $functionality = dirname(__DIR__, 3) . '/public/includes/functionality/';
        require_once $functionality . 'event_fields.php';
        require_once $functionality . 'content_writes.php';
        require_once $functionality . 'verifications.php';
    }

    public function testDateOnlyEventsDropTheirTimes(): void
    {
        $this->assertSame(
            ['dateStart' => '2027-04-02 00:00:00', 'dateFinish' => '2027-04-02 23:59:00', 'datePrecision' => 'date'],
            lanlistApplyDatePrecision(['dateStart' => '2027-04-02 18:00:00', 'dateFinish' => '2027-04-02 00:00:00', 'datePrecision' => 'date'])
        );

        $timed = ['dateStart' => '2027-04-02 18:00:00', 'dateFinish' => '2027-04-04 12:00:00', 'datePrecision' => 'datetime'];
        $this->assertSame($timed, lanlistApplyDatePrecision($timed));
    }

    public function testDatesShowTimesOnlyWhenKnown(): void
    {
        $this->assertSame('Fri 2nd Apr 2027 6:00pm', lanlistFormatEventDateTime('2027-04-02 18:00:00', ['datePrecision' => 'datetime']));
        $this->assertSame('Fri 2nd Apr 2027 6:00pm', lanlistFormatEventDateTime('2027-04-02 18:00:00', []));
        $this->assertSame('Fri 2nd Apr 2027', lanlistFormatEventDateTime('2027-04-02 00:00:00', ['datePrecision' => 'date']));
    }

    public function testCountriesWithOneTimeGetIt(): void
    {
        $this->assertSame('Europe/Paris', lanlistTimezoneForCountry('France'));
        $this->assertSame('Europe/London', lanlistTimezoneForCountry('United Kingdom'));
        $this->assertSame('Europe/Berlin', lanlistTimezoneForCountry('Germany'), 'Busingen keeps Berlin time');
        $this->assertNull(lanlistTimezoneForCountry('United States'));
        $this->assertNull(lanlistTimezoneForCountry('Atlantis'));
    }

    public function testOutcomesDependOnWhatWasChecked(): void
    {
        $this->assertArrayHasKey('no_upcoming_events', lanlistVerificationOutcomes('organizer'));
        $this->assertArrayHasKey('website_unreachable', lanlistVerificationOutcomes('organizer'));
        $this->assertArrayHasKey('cancelled', lanlistVerificationOutcomes('event'));
        $this->assertArrayNotHasKey('no_upcoming_events', lanlistVerificationOutcomes('event'));
        $this->assertSame([], lanlistVerificationOutcomes('venue'));
        foreach (LANLIST_ORGANIZER_OUTCOMES_THAT_CHECK as $outcome) {
            $this->assertArrayHasKey($outcome, lanlistVerificationOutcomes('organizer'));
        }
    }

    public function testNamesAreComparedWithoutCaseAccentsOrPunctuation(): void
    {
        $this->assertSame('lanpartyete2027', DuplicatesController::normalize('LAN-Party Été 2027!'));
        $this->assertSame(DuplicatesController::normalize('Gamers Assembly'), DuplicatesController::normalize('gamers  assembly.'));
    }
}
