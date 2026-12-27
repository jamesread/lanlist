<?php

require_once 'includes/classes/FormHelpers.php';

use libAllure\Form;
use libAllure\Session;
use libAllure\ElementHidden;
use libAllure\ElementInput;
use libAllure\ElementNumeric;
use libAllure\ElementAutoSelect;
use libAllure\ElementCheckbox;
use libAllure\ElementSelect;
use libAllure\ElementTextbox;
use libAllure\ElementDate;
use libAllure\Logger;

class FormEditEvent extends Form
{
    public function __construct()
    {
        parent::__construct('formEditEvent', 'Edit Event');

        if (!Session::isLoggedIn()) {
            redirect(url('login'), 'You need to login before editing an event.');
        }

        $event = $this->getEvent();

        $isAdmin = Session::hasPriv('MODERATE_EVENTS');
        $isOwner = lanlistUserBelongsToOrganizer($event['organizer']);

        if (!$isAdmin && !$isOwner) {
            throw new libAllure\exceptions\SimpleFatalError('You do not have permission to edit this event.');
        } elseif ($isAdmin) {
            $el = FormHelpers::getOrganizerList(true, true);
            $el->setValue($event['organizer']);
            // Only users who can create organizers outright: without CREATE_ORGANIZERS,
            // FormNewOrganizer assigns the new organizer to the current user's own account.
            if (Session::hasPriv('CREATE_ORGANIZERS')) {
                $el->description = '<a href = "formHandler.php?formClazz=FormNewOrganizer">New organizer</a>';
            }
            $this->addElement($el);
        }

        $this->addElement(new ElementHidden('id', 'event id', $event['id']));
        $this->addElement(new ElementInput('title', 'Title', $event['title']));
                $this->getElement('title')->setMinMaxLengths(5, 128);

        if ($isAdmin) {
                $this->addElement(FormHelpers::getVenueListElement(null, true));
        } else {
                $this->addElement(FormHelpers::getVenueListElement(Session::getUser()->getData('organization'), true));
        }

        // Trim seconds from dates as it messes up browser 
        $event['dateStart'] = date_create($event['dateStart'])->format('Y-m-d H:i');
        $event['dateFinish'] = date_create($event['dateFinish'])->format('Y-m-d H:i');
        
        $this->getElement('venue')->setValue($event['venue']);
		$this->addElement(new ElementInput('fuzzyDate', 'Fuzzy date', null, 'Optional. Type dates like "April 2–4, 2027" or "30 April – 2 May 2027" to fill in Start and Finish (times are kept).'));
		$this->getElement('fuzzyDate')->setMinMaxLengths(0, 64);
		$this->addScript(<<<EOF
(function () {
    var s = document.createElement('script');
    s.src = 'resources/javascript/fuzzy-date.js?v=1';
    s.onload = function () {
        window.lanlistAttachFuzzyDate('formEditEvent-fuzzyDate', 'formEditEvent-dateStart', 'formEditEvent-dateFinish');
    };
    document.body.appendChild(s);
})();
EOF);

        $this->addElement(new ElementDate('dateStart', 'Start', $event['dateStart']));
        $this->addElement(new ElementDate('dateFinish', 'Finish', $event['dateFinish']));
        $this->addElement(new ElementSelect('datePrecision', 'Times', $event['datePrecision'] ?? 'datetime', 'Choose "Dates only" when the hours are not announced yet: the site then shows just the dates.'))->addOptions(dataDatePrecisions());
            $s = <<<EOF
const dateStart = document.getElementById('formEditEvent-dateStart');
const dateFinish = document.getElementById('formEditEvent-dateFinish');

dateStart.onchange = () => {
    dateFinish.value = dateStart.value;
}
EOF;
        $this->addScript($s);

        $this->addElement(new ElementInput('website', 'Event website', $event['website']));
        $this->addElementAgeRestrictions($event['ageRestrictions']);
        $this->addElement(new ElementSelect('showers', 'Showers', $event['showers']))->addOptions(dataShowers());
		$this->addElement(new ElementSelect('sleeping', 'Sleeping', $event['sleeping']))->addOptions(dataSleeping());
        $this->addElement(new ElementSelect('alcohol', 'Alcohol policy?', $event['alcohol']))->addOptions(dataAlcohol());
        $this->addElement(new ElementSelect('smoking', 'Smoking area?', $event['smoking']))->addOptions(dataSmoking());
        $this->addElement(new ElementNumeric('networkMbps', 'Network (mbps)', $event['networkMbps']));
        $this->getElement('networkMbps')->addSuggestedValue('100', 'Old 100 meg network');
        $this->getElement('networkMbps')->addSuggestedValue('1000', 'Shiny Gigabit network');
        $this->addElement(new ElementNumeric('internetMbps', 'Internet (mbps)', $event['internetMbps'], 'If you have an internet connection, what speed is it? Enter 0 for no connection.'));
        $this->getElement('internetMbps')->addSuggestedValue('0', 'No internet!');
        $this->getElement('internetMbps')->addSuggestedValue('2', '2mbps');
        $this->getElement('internetMbps')->addSuggestedValue('8', '8mbps');
		$this->addElement(new ElementNumeric('numberOfSeats', 'Number of seats', $event['numberOfSeats']));
        $this->addElement(new ElementTextbox('blurb', 'Additional blurb', htmlify($event['blurb'])));
        $this->addElement(new ElementSelect('ticketStatus', 'Ticket sales', (string) ($event['ticketStatus'] ?? '')))->addOptions(dataTicketStatuses());
        $this->addElement(new ElementInput('ticketUrl', 'Ticket website', (string) ($event['ticketUrl'] ?? ''), 'Optional. Where to buy tickets or register, if not the event website.'));
        $this->getElement('ticketUrl')->setMinMaxLengths(0, 1024);

        $this->addDefaultButtons('Save');
    }

    protected function addElementAgeRestrictions($value)
    {
        $el = $this->addElement(new ElementSelect('ageRestrictions', 'Age Restrictions'));
        $el->addOption('Not known', '');
        $el->addOption('Over 18s Only');
        $el->addOption('Under 18s must be accompanied');
        $el->addOption('Under 18s require parents consent');
        $el->setValue($value);
    }

    private function getEvent()
    {
        global $db;

        $id = 0;
        if (isset($_REQUEST['formEditEvent-id']) && $_REQUEST['formEditEvent-id'] !== '') {
            $id = (int) $_REQUEST['formEditEvent-id'];
        }

        if ($id <= 0) {
            throw new libAllure\exceptions\SimpleFatalError(
                'Event id is required to edit an event. Open edit from the event page.'
            );
        }

        $sql = 'SELECT e.* FROM events e WHERE e.id = :id LIMIT 1';
        $stmt = $db->prepare($sql);
        $stmt->bindValue(':id', $id);
        $stmt->execute();

        if ($stmt->numRows() === 0) {
            throw new libAllure\exceptions\SimpleFatalError('Event not found.');
        }

        $event = $stmt->fetchRow();

        return $event;
    }

    protected function validateExtended()
    {
        $ticketUrl = trim((string) $this->getElementValue('ticketUrl'));
        if ($ticketUrl !== '' && !preg_match('#^https?://[^\s/$.?\#][^\s]*$#i', $ticketUrl)) {
            $this->setElementError('ticketUrl', 'Must be an http:// or https:// address.');
        }

        // Only moderators get the organizer field.
        if (!Session::hasPriv('MODERATE_EVENTS')) {
            return;
        }

        require_once __DIR__ . '/../functionality/content_writes.php';
        $error = lanlistEventOrganizerError($this->getEvent(), $this->getElementValue('organizer'));
        if ($error !== null) {
            $this->setElementError('organizer', $error);
        }
    }

    public function process()
    {
        require_once __DIR__ . '/../functionality/content_writes.php';

        $eventId = (int) $this->getElementValue('id');
        $numberOfSeats = $this->getElementValue('numberOfSeats');

        lanlistUpdateEvent($eventId, [
            'title' => $this->getElementValue('title'),
            'venue' => $this->getElementValue('venue'),
            'dateStart' => $this->getElementValue('dateStart'),
            'dateFinish' => $this->getElementValue('dateFinish'),
            'website' => $this->getElementValue('website'),
            'showers' => $this->getElementValue('showers'),
            'sleeping' => $this->getElementValue('sleeping'),
            'ageRestrictions' => $this->getElementValue('ageRestrictions'),
            'smoking' => $this->getElementValue('smoking'),
            'alcohol' => $this->getElementValue('alcohol'),
            'numberOfSeats' => $numberOfSeats === '' || $numberOfSeats === null ? null : $numberOfSeats,
            'networkMbps' => empty($this->getElementValue('networkMbps')) ? null : $this->getElementValue('networkMbps'),
            'internetMbps' => empty($this->getElementValue('internetMbps')) ? null : $this->getElementValue('internetMbps'),
            'blurb' => $this->getElementValue('blurb'),
            'organizer' => Session::hasPriv('MODERATE_EVENTS') ? $this->getElementValue('organizer') : null,
            'datePrecision' => array_key_exists((string) $this->getElementValue('datePrecision'), dataDatePrecisions()) ? (string) $this->getElementValue('datePrecision') : 'datetime',
            'ticketStatus' => array_key_exists((string) $this->getElementValue('ticketStatus'), dataTicketStatuses()) && $this->getElementValue('ticketStatus') !== '' ? (string) $this->getElementValue('ticketStatus') : null,
            'ticketUrl' => trim((string) $this->getElementValue('ticketUrl')) === '' ? null : trim((string) $this->getElementValue('ticketUrl')),
        ]);

        redirect(url('event', ['id' => $eventId]), 'Event updated.');
    }
}
