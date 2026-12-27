<?php

require_once 'includes/classes/FormHelpers.php';

use libAllure\Form;
use libAllure\Session;
use libAllure\ElementHtml;
use libAllure\ElementInput;
use libAllure\ElementNumeric;
use libAllure\Logger;

class FormNewVenue extends Form
{
    public function __construct()
    {
        parent::__construct('newVenue', 'New Venue');

        if (!Session::isLoggedIn()) {
            redirect(url('login'), 'You need to login before creating a venue.');
        }

        $this->addElement(new ElementHtml('desc', null, 'A venue is a physical place where an event will be hosted, this may be a convention centre, a hall or just your house. You can specify detail such as sleeping arangements when the event is created. <br /><br /><strong>Note</strong> that organizations do not "own" venues, and other organizers can schedule their events at a venue that they did not create. For this reason, once you create a venue, only an admin can edit it.'));
        $this->addElement(new ElementInput('title', 'Title', null, 'eg: Budleigh Salterton town hall, Cheltenham Racecourse, etc.'));
        $this->addElement(FormHelpers::getElementCountry('United Kingdom'));
        $this->addAddressElements([]);
        $this->addElement(new ElementHtml('locationDesc', null, '<br />The geodetic (WGS84) latitude/longitude of your venue. This can be awkward, but it allows us to put a pin on the map. We cannot use post/zip codes because many countries do not have them! <a href = "https://www.latlong.net/">https://www.latlong.net/</a> will convert an address to a rough lat/lng. '));
		$ml = $this->addElement(new ElementInput('magicLocation', 'Magic Location'));
		$ml->description = 'Paste in a lat/lng pair like "<strong>51.123, -0.123</strong>" and the fields below will be filled in automatically. This field is not required.';
        $e = <<<EOF
const magic = document.getElementById('newVenue-magicLocation');

magic.onchange = () => {
    console.log("onc");
    if (magic.value.includes(", ")) {
        const text = magic.value;
        const regex = /([-+]?\d+\.\d+),[ ]?([-+]?\d+\.\d+)/;
        const match = text.match(regex);

        if (match) {
            document.getElementById('newVenue-lat').value = match[1];
            document.getElementById('newVenue-lng').value = match[2];
        }

        magic.setCustomValidity('');
    } else {
        magic.setCustomValidity('Cannot parse');
        magic.reportValidity();
    }
}
EOF;
        $this->addScript($e);
        $this->addElement(new ElementNumeric('lat', 'Latitude'))->setAllowNegative(true);
        $this->addElement(new ElementNumeric('lng', 'Longitude'))->setAllowNegative(true);
        $this->addDefaultButtons('Create Venue');

        $this->requireFields(array('title', 'lat', 'lng', 'country'));
    }

    public function validateExtended()
    {
    }

    public function process()
    {
        require_once __DIR__ . '/../functionality/content_writes.php';

        $venueId = lanlistCreateVenue([
            'title' => $this->getElementValue('title'),
            'lat' => $this->getElementValue('lat'),
            'lng' => $this->getElementValue('lng'),
            'country' => $this->getElementValue('country'),
        ] + $this->addressValues());

        redirect(url('venue', ['id' => $venueId]), 'Venue created.');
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
