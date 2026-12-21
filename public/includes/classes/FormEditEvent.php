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
        $isOwner = Session::getUser()->getData('organization') == $event['organizer'];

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
        // Only moderators get the organizer field. A published event must keep an organizer
        // (see lanlistEventPublishBlockers()); unpublish it first if it really needs none.
        if (!Session::hasPriv('MODERATE_EVENTS')) {
            return;
        }

        $event = $this->getEvent();
        if (!empty($event['published']) && (int) $this->getElementValue('organizer') <= 0) {
            $this->setElementError('organizer', 'A published event must have an organizer. Unpublish the event first to remove its organizer.');
        }
    }

    public function process()
    {
        global $db;

        if (!canEditEvent($this->getEvent()['organizer'])) {
            throw new libAllure\exceptions\SimpleFatalError('You do not have permission to edit this event.');
        }

        require_once __DIR__ . '/../functionality/edit_notifications.php';

        $eventId = (int) $this->getElementValue('id');
        $before = $this->getEvent();

		$networkMbps = $this->getElementValue('networkMbps');

		if (empty($networkMbps)) {
			$networkMbps = null;
		}

		$internetMbps = $this->getElementValue('internetMbps');

		if (empty($internetMbps)) {
			$internetMbps = null;
		}

		$numberOfSeats = $this->getElementValue('numberOfSeats');

		if ($numberOfSeats === '' || $numberOfSeats === null) {
			$numberOfSeats = null;
		}

        $sql = 'UPDATE events SET title = :title, venue = :venue, dateStart = :dateStart, dateFinish = :dateFinish, website = :website, showers = :showers, sleeping = :sleeping, ageRestrictions = :ageRestrictions, smoking = :smoking, alcohol = :alcohol, numberOfSeats = :numberOfSeats, networkMbps = :networkMbps, internetMbps = :internetMbps, blurb = :blurb, organizer = :organizer WHERE id = :id';
        $stmt = $db->prepare($sql);
        $stmt->bindValue(':id', $this->getElementValue('id'));
        $stmt->bindValue(':title', $this->getElementValue('title'));
        $stmt->bindValue(':dateStart', $this->getElementValue('dateStart'));
        $stmt->bindValue(':dateFinish', $this->getElementValue('dateFinish'));
        $stmt->bindValue(':ageRestrictions', $this->getElementvalue('ageRestrictions'));
        $stmt->bindValue(':website', $this->getElementvalue('website'));
        $stmt->bindValue(':showers', $this->getElementvalue('showers'));
        $stmt->bindValue(':sleeping', $this->getElementvalue('sleeping'));
        $stmt->bindValue(':alcohol', $this->getElementValue('alcohol'));
        $stmt->bindValue(':smoking', $this->getElementValue('smoking'));
        $stmt->bindValue(':networkMbps', $networkMbps);
        $stmt->bindValue(':internetMbps', $internetMbps);
        $stmt->bindValue(':numberOfSeats', $numberOfSeats);
        $stmt->bindValue(':blurb', $this->getElementValue('blurb'));
        $stmt->bindValue(':venue', $this->getElementValue('venue'));

        if (Session::getUser()->hasPriv('MODERATE_EVENTS')) {
            $stmt->bindValue(':organizer', $this->getElementvalue('organizer'));
        } else {
            $event = $this->getEvent();
            $stmt->bindValue(':organizer', $event['organizer']);
        }

        $stmt->execute();

        $after = $this->getEvent();
        $changes = lanlistCollectEventEditChanges($before, $after);
        lanlistSendEventEditNotifications(
            $eventId,
            Session::getUser()->getUsername(),
            $changes
        );

        Logger::messageAudit('Event ' . $this->getElementValue('title') . ' (' . $this->getElementValue('id') . ') edited by: ' . Session::getUser()->getUsername(), 'EDIT_EVENT');

        redirect(url('event', ['id' => $this->getElementValue('id')]), 'Event updated.');
    }
}
