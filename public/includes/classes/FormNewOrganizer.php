<?php

use libAllure\Form;
use libAllure\Session;
use libAllure\ElementHtml;
use libAllure\ElementInput;
use libAllure\ElementTextbox;
use libAllure\Logger;

class FormNewOrganizer extends Form
{
    public function __construct()
    {
        parent::__construct('newOrganizer', 'New Organizer');

        if (!Session::isLoggedIn()) {
            redirect(url('login'), 'You need to login before creating an organizer.');
        }

        if (Session::getUser()->hasPriv('CREATE_ORGANIZERS')) {
            $this->addElement(new ElementHtml('description', null, 'This will appear in the organizers list as soon as you submit the form.'));
        } else {
            $currentOrganizer = Session::getUser()->getData('organization');

            if (empty($currentOrganizer) && $currentOrganizer != 0) {
                throw new Exception('Cannot create another organizer, you already have one aginst your account');
            }

            $this->addElement(new ElementHtml('description', null, 'This will not appear in the organizers list immidiately, it will first have to be approved by one of our smiling friendly admins - they accept bribes in the form of cake.'));
        }

        $this->addElement(new ElementInput('title', 'Title'));
        $this->getElement('title')->setMinMaxLengths(1, 128);
        $this->addElement(new ElementInput('websiteUrl', 'Website URL'));
        $this->getElement('websiteUrl')->setMinMaxLengths(0, 255);
        $this->addElement(new ElementTextbox('blurb', 'Blurb', null, 'A blurb describes the organizer, prehaps the year you started, how experienced you are, or if you like cake. Its best to leave event specific information to when you go to create events.'));

        $this->addDefaultButtons('Create Organizer');
    }

    public function validateExtended()
    {
        if (!$this->isOrganizerNameUnique()) {
            $this->getElement('title')->setValidationError("There is another organizer with this name.");
        }
    }

    public function isOrganizerNameUnique()
    {
        require_once __DIR__ . '/../functionality/content_writes.php';

        return !lanlistOrganizerTitleTaken((string) $this->getElementValue('title'));
    }

    public function process()
    {
        require_once __DIR__ . '/../functionality/content_writes.php';

        $created = lanlistCreateOrganizer([
            'title' => $this->getElementValue('title'),
            'websiteUrl' => $this->getElementValue('websiteUrl'),
            'blurb' => $this->getElementValue('blurb'),
        ]);

        if ($created['published']) {
            addHistoryLink(url('organizer', ['id' => $created['id']]), 'Created org: ' . $this->getElementValue('title'));
            redirect(url('organizer', ['id' => $created['id']]), 'Organizer created.');
        }

        redirect(url('organizer', ['id' => $created['id']]), 'Organizer assigned to you.');
    }
}
