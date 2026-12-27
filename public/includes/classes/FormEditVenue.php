<?php

require_once 'includes/classes/FormHelpers.php';

use libAllure\ElementInput;
use libAllure\ElementHidden;
use libAllure\ElementPassword;

use libAllure\Form;
use libAllure\Session;

class FormEditVenue extends Form
{
    public function __construct()
    {
        parent::__construct('formEditVenue', 'Edit Venue');

        if (!Session::isLoggedIn()) {
            redirect(url('login'), 'You need to login before editing a venue.');
        }

        if (!Session::hasPriv('EDIT_VENUE') && !Session::hasPriv('SUPERUSER')) {
            throw new \libAllure\exceptions\SimpleFatalError('You do not have permission to edit venues.');
        }

        $venue = $this->getVenue();

        $this->addElement(new ElementHidden('id', null, $venue['id']));
        $this->addElement(new ElementInput('title', 'Title', $venue['title']));
        $this->addElement(new ElementInput('lat', 'Lat', $venue['lat']));
        $this->getElement('lat')->setMinMaxLengths(1, 10);
        $this->addElement(new ElementInput('lng', 'Lng', $venue['lng']));
        $this->getElement('lng')->setMinMaxLengths(1, 10);
        $this->addElement(FormHelpers::getElementCountry($venue['country']));
        $this->addAddressElements($venue);

        $this->addDefaultButtons();
    }

    private function getVenue()
    {
        $id = 0;
        if (isset($_REQUEST['formEditVenue-id']) && $_REQUEST['formEditVenue-id'] !== '') {
            $id = (int) $_REQUEST['formEditVenue-id'];
        }

        if ($id <= 0) {
            throw new \libAllure\exceptions\SimpleFatalError(
                'Venue id is required to edit a venue. Open edit from the venue page.'
            );
        }

        return fetchVenue($id);
    }

    public function process()
    {
        require_once __DIR__ . '/../functionality/content_writes.php';

        $venueId = (int) $this->getElementValue('id');
        lanlistUpdateVenue($venueId, [
            'title' => $this->getElementValue('title'),
            'lat' => $this->getElementValue('lat'),
            'lng' => $this->getElementValue('lng'),
            'country' => $this->getElementValue('country'),
        ] + $this->addressValues());

        redirect(url('venue', ['id' => $venueId]), 'Venue updated.');
    }

    /** Street address, town or city, region and postcode: all optional (LANLIST_VENUE_ADDRESS_FIELDS). */
    private function addAddressElements(array $venue): void
    {
        $labels = [
            'streetAddress' => ['Street address', 'eg: 12 Rue de la Paix'],
            'locality' => ['Town or city', null],
            'region' => ['Region, county or state', 'Optional.'],
            'postalCode' => ['Postcode', 'Optional; leave blank where there are none.'],
        ];
        foreach (LANLIST_VENUE_ADDRESS_FIELDS as $field => $max) {
            $el = $this->addElement(new ElementInput($field, $labels[$field][0], $venue[$field] ?? null, $labels[$field][1]));
            $el->setMinMaxLengths(0, $max);
        }
    }

    /** @return array<string, ?string> */
    private function addressValues(): array
    {
        $values = [];
        foreach (array_keys(LANLIST_VENUE_ADDRESS_FIELDS) as $field) {
            $values[$field] = $this->getElementValue($field);
        }

        return $values;
    }

}
