<?php

use libAllure\ElementSelect;

/**
 * Select for integer ids. libAllure's ElementSelect marks an option selected only when its key
 * (an int, as PHP array keys) is === the value, but values arrive as NULL (from the DB) or strings
 * (from $_POST when a form is redisplayed after a validation error). Neither matches, so no option
 * is selected and the browser shows, and submits, the first one. Normalise the value before rendering.
 */
class LanlistIdSelect extends ElementSelect
{
    public function render()
    {
        if (($this->value === null || $this->value === '') && array_key_exists(0, $this->options)) {
            $this->value = 0;
        } elseif (is_string($this->value) && ctype_digit($this->value)) {
            $this->value = (int) $this->value;
        }

        return parent::render();
    }
}

abstract class FormHelpers
{
    public static function getVenueListElement($includeNull = false)
    {
        global $db;

                $sql = 'SELECT v.id, v.title, v.country FROM venues v ORDER BY v.country, v.title ASC';
                $stmt = $db->prepare($sql);
        $stmt->execute();

        $el = new ElementSelect('venue', 'Venue');

        if ($includeNull) {
            $el->addOption('(null)', '');
        }

        if ($stmt->numRows() == 0) {
            throw new Exception('No venues found for this organizer.');
        } else {
            foreach ($stmt->fetchAll() as $venue) {
                $el->addOption($venue['country'] . ', ' . $venue['title'], $venue['id']);
            }
        }
    
        $el->description = '<a href = "formHandler.php?formClazz=FormNewVenue">New Venue</a>';

        return $el;
    }

    /**
     * @return array<int, array<int, array{id: int|string, title: string, country: string}>>
     */
    public static function fetchVenuesUsedByOrganizers(): array
    {
        global $db;

        $sql = 'SELECT e.organizer AS organizerId, v.id, v.title, v.country, MAX(e.dateStart) AS lastUsed
                FROM events e
                INNER JOIN venues v ON e.venue = v.id
                WHERE e.organizer IS NOT NULL
                GROUP BY e.organizer, v.id, v.title, v.country
                ORDER BY e.organizer ASC, lastUsed DESC';
        $stmt = $db->prepare($sql);
        $stmt->execute();

        $byOrganizer = [];
        foreach ($stmt->fetchAll() as $row) {
            $organizerId = (int) $row['organizerId'];
            $byOrganizer[$organizerId][] = [
                'id' => $row['id'],
                'title' => $row['title'],
                'country' => $row['country'],
            ];
        }

        return $byOrganizer;
    }


    public static function getCountryList(): array
    {
        return [
        "Afghanistan",
        "Albania",
        "Algeria",
        "Andorra",
        "Angola",
        "Antigua and Barbuda",
        "Argentina",
        "Armenia",
        "Australia",
        "Austria",
        "Azerbaijan",
        "Bahamas",
        "Bahrain",
        "Bangladesh",
        "Barbados",
        "Belarus",
        "Belgium",
        "Belize",
        "Benin",
        "Bhutan",
        "Bolivia",
        "Bosnia and Herzegovina",
        "Botswana",
        "Brazil",
        "Brunei",
        "Bulgaria",
        "Burkina Faso",
        "Burundi",
        "Cambodia",
        "Cameroon",
        "Canada",
        "Cape Verde",
        "Central African Republic",
        "Chad",
        "Chile",
        "China",
        "Colombi",
        "Comoros",
        "Congo (Brazzaville)",
        "Congo",
        "Costa Rica",
        "Cote d'Ivoire",
        "Croatia",
        "Cuba",
        "Cyprus",
        "Czech Republic",
        "Denmark",
        "Djibouti",
        "Dominica",
        "Dominican Republic",
        "East Timor (Timor Timur)",
        "Ecuador",
        "Egypt",
        "El Salvador",
        "Equatorial Guinea",
        "Eritrea",
        "Estonia",
        "Ethiopia",
        "Fiji",
        "Finland",
        "France",
        "Gabon",
        "Gambia, The",
        "Georgia",
        "Germany",
        "Ghana",
        "Greece",
        "Grenada",
        "Guatemala",
        "Guinea",
        "Guinea-Bissau",
        "Guyana",
        "Haiti",
        "Honduras",
        "Hungary",
        "Iceland",
        "India",
        "Indonesia",
        "Iran",
        "Iraq",
        "Ireland",
        "Israel",
        "Italy",
        "Jamaica",
        "Japan",
        "Jordan",
        "Kazakhstan",
        "Kenya",
        "Kiribati",
        "Korea, North",
        "Korea, South",
        "Kuwait",
        "Kyrgyzstan",
        "Laos",
        "Latvia",
        "Lebanon",
        "Lesotho",
        "Liberia",
        "Libya",
        "Liechtenstein",
        "Lithuania",
        "Luxembourg",
        "Macedonia",
        "Madagascar",
        "Malawi",
        "Malaysia",
        "Maldives",
        "Mali",
        "Malta",
        "Marshall Islands",
        "Mauritania",
        "Mauritius",
        "Mexico",
        "Micronesia",
        "Moldova",
        "Monaco",
        "Mongolia",
        "Morocco",
        "Mozambique",
        "Myanmar",
        "Namibia",
        "Nauru",
        "Nepa",
        "Netherlands",
        "New Zealand",
        "Nicaragua",
        "Niger",
        "Nigeria",
        "Norway",
        "Oman",
        "Pakistan",
        "Palau",
        "Panama",
        "Papua New Guinea",
        "Paraguay",
        "Peru",
        "Philippines",
        "Poland",
        "Portugal",
        "Qatar",
        "Romania",
        "Russia",
        "Rwanda",
        "Saint Kitts and Nevis",
        "Saint Lucia",
        "Saint Vincent",
        "Samoa",
        "San Marino",
        "Sao Tome and Principe",
        "Saudi Arabia",
        "Senegal",
        "Serbia and Montenegro",
        "Seychelles",
        "Sierra Leone",
        "Singapore",
        "Slovakia",
        "Slovenia",
        "Solomon Islands",
        "Somalia",
        "South Africa",
        "Spain",
        "Sri Lanka",
        "Sudan",
        "Suriname",
        "Swaziland",
        "Sweden",
        "Switzerland",
        "Syria",
        "Taiwan",
        "Tajikistan",
        "Tanzania",
        "Thailand",
        "Togo",
        "Tonga",
        "Trinidad and Tobago",
        "Tunisia",
        "Turkey",
        "Turkmenistan",
        "Tuvalu",
        "Uganda",
        "Ukraine",
        "United Arab Emirates",
        "United Kingdom",
        "United States",
        "Uruguay",
        "Uzbekistan",
        "Vanuatu",
        "Vatican City",
        "Venezuela",
        "Vietnam",
        "Yemen",
        "Zambia",
        "Zimbabwe"
        ];
    }

    public static function getElementCountry($currentValue = null)
    {
        $el = new ElementSelect('country', 'Country');

        foreach (self::getCountryList() as $country) {
            $el->addOption($country);
        }

        $el->setValue($currentValue);

        return $el;
    }


    public static function getOrganizerList($includeNull = false, $includeNonPublic = false)
    {
        global $db;

        $sql = 'SELECT o.id, o.title FROM organizers o WHERE 1=1';
        if (!$includeNonPublic) {
            $sql .= lanlistSqlPublicOrganizerVisible('o');
        }
        $sql .= ' ORDER BY o.title ASC';
        $stmt = $db->prepare($sql);
        $stmt->execute();

        $el = new LanlistIdSelect('organizer', 'Organizer');

        foreach ($stmt->fetchAll() as $orgie) {
            $el->addOption($orgie['title'], $orgie['id']);
        }

        if ($includeNull) {
            $el->addOption('(null)', 0);
        }

        return $el;
    }
}

/**
 * Password input with an autocomplete hint, so password managers fill the login form and offer a
 * strong password on the register form. libAllure's ElementPassword renders no such attribute.
 */
class LanlistPasswordElement extends \libAllure\ElementPassword
{
    public function __construct($name, $caption, private string $autocomplete = 'current-password')
    {
        parent::__construct($name, $caption);
    }

    public function render()
    {
        return sprintf(
            '<input id = "%s" name = "%s" type = "password" autocomplete = "%s" />',
            $this->name,
            $this->name,
            htmlspecialchars($this->autocomplete, ENT_QUOTES, 'UTF-8')
        );
    }
}

/** A text input with extra attributes (type, autocomplete...), rendered by libAllure's ElementInput. */
function lanlistInputElement(string $name, string $caption, string $type = 'text', string $extraHtml = ''): \libAllure\ElementInput
{
    $el = new \libAllure\ElementInput($name, $caption);
    $el->type = $type;
    $el->extraHtml = $extraHtml;

    return $el;
}
