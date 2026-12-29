function showSetLocationForm()
{
    $("#formSetLocationContainer").show();
    $("#linkShowSetLocationForm").hide();
}

function getCookieContent(cookieSearch)
{
    var cookieList = document.cookie.split(';');
    var theContent = null;

    $(cookieList).each(function (index, item) {
        cookie = item.split('=');

        if (cookie[0].trim() == cookieSearch) {
            theContent = cookie[1];
        }
    });

    return theContent;
}

function onEventMarkerClicked(eventObject, marker)
{
    window.lastEvent = eventObject;

    showInfobox(eventObject, marker);
}

function showInfobox(eventObject, marker)
{
    if (window.infoBox != null) {
        window.infoBox.close();
    }

    const wrap = document.createElement('div');

    const bannerUrl = eventObject.bannerUrl;
    if (typeof bannerUrl === 'string' && bannerUrl.indexOf('resources/images/organizer-logos/') === 0) {
        const img = document.createElement('img');
        img.className = 'bannerSmall';
        img.alt = '';
        img.src = bannerUrl;
        wrap.appendChild(img);
    }

    const eventId = Number(eventObject.id);
    const safeId = Number.isFinite(eventId) ? String(eventId) : '';

    // Friendly URLs only when the page was served through the router (see Lanlist\Routing\Urls).
    const eventUrl = document.documentElement.dataset.friendlyUrls === '1'
        ? '/events/' + safeId
        : 'viewEvent.php?id=' + safeId;

    const h2 = document.createElement('h2');
    const titleLink = document.createElement('a');
    titleLink.href = eventUrl;
    titleLink.textContent = (eventObject.organizerTitle || '') + ' - ' + (eventObject.eventTitle || '');
    h2.appendChild(titleLink);
    wrap.appendChild(h2);

    const p = document.createElement('p');
    const appendLabeledLine = function (label, value) {
        const strong = document.createElement('strong');
        strong.textContent = label;
        p.appendChild(strong);
        p.appendChild(document.createTextNode(' ' + (value != null ? String(value) : '')));
        p.appendChild(document.createElement('br'));
    };
    appendLabeledLine('Starts:', eventObject.dateStartHuman);
    appendLabeledLine('Finishes:', eventObject.dateFinishHuman);
    appendLabeledLine('Seats:', eventObject.numberOfSeats);
    p.appendChild(document.createElement('br'));

    const more = document.createElement('a');
    more.href = eventUrl;
    more.textContent = 'More info...';
    p.appendChild(more);
    wrap.appendChild(p);

    window.infoBox = new google.maps.InfoWindow({
        content: wrap
    });

    window.infoBox.open(window.map, marker);
}

/** The visitor's GeoIP country from geoip.php: { country, eventsCountry: { name, flag, url } | null }. */
function lanlistGeoGuess()
{
    return fetch('geoip.php', { credentials: 'same-origin' })
        .then(r => r.ok ? r.json() : {})
        .catch(() => ({}))
}

/** "Show events in <country>." in the next-events box, when the visitor's country has upcoming events. */
function lanlistShowGeoCountryLink(guess)
{
    const show = () => {
        const p = document.querySelector('.nextEvents-geoCountry')
        const c = guess && guess.eventsCountry
        // Only a link on this site: no scheme, no //host.
        if (!p || !c || typeof c.url !== 'string' || /^([a-z][a-z0-9+.-]*:|\/\/)/i.test(c.url)) {
            return
        }

        const a = document.createElement('a')
        a.href = c.url
        a.textContent = (c.flag ? c.flag + ' ' : '') + c.name
        p.replaceChildren('Show events in ', a, '.')
        p.hidden = false
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', show)
    } else {
        show()
    }
}

// Resolves with the Google map once renderMap() has made it. Markers wait for it: until then
// window.map is the <div id="map"> element (the browser's named access), not a map.
let lanlistResolveMap
window.lanlistMapReady = new Promise(resolve => { lanlistResolveMap = resolve })

/**
 * Makes the map straight away; country (a name, or a promise of one, e.g. from lanlistGeoGuess())
 * only decides where it is centred, so a slow GeoIP lookup doesn't hold up the markers.
 */
async function renderMap(country)
{
    const { Map } = await google.maps.importLibrary("maps");

    window.map = new Map(document.getElementById('map'), {
        zoom: 5,
        mapId: 'lanlist',
        center: { lat: 55.729639, lng: 4.603271 }
    })
    lanlistResolveMap(window.map)

    Promise.resolve(country).then(name => {
        if (name) {
            countryZoom(name)
        }
    }).catch(e => console.error("Could not get location", e))
}


function countryZoom(country) {
  const geocoder = new google.maps.Geocoder()

  geocoder.geocode({address: country}, (results, status) => {
    if (status == google.maps.GeocoderStatus.OK) {
      window.map.setCenter(results[0].geometry.location);
      window.map.fitBounds(results[0].geometry.viewport);
    }
  })

}

function focusOnMarker(marker)
{

}

async function addMarker(lat, lng, title, iconUrl, clickable, focus)
{
    const { AdvancedMarkerElement } = await google.maps.importLibrary("marker")
    await window.lanlistMapReady

    let markerSettings = {
        position: { lat: lat, lng: lng},
        map: window.map,
        title: title,
        gmpClickable: clickable
    }

    if (iconUrl != null) {
        const img = document.createElement('img')
        img.setAttribute('title', title)
        img.setAttribute('alt', title)
        img.setAttribute('width', '16')
        img.setAttribute('height', '16')
        img.src = iconUrl
        img.classList.add('favicon')

        markerSettings.content = img
    }

    const marker = new AdvancedMarkerElement(markerSettings);

    if (focus) {
        window.map.setZoom(8);
        window.map.setCenter(markerSettings.position);
    }

    return marker
}

function addMarkerEvent(evt, focus)
{
    addMarker(evt.venueLat, evt.venueLng, evt.eventTitle, getEventIcon(evt), true, focus).then(marker => {
        marker.addListener('gmp-click', function () {
            onEventMarkerClicked(evt, marker);
        });
    })
}

function getEventIcon(evt)
{
    // organizerHasFavicon is false when the favicon fetch failed: use the standard markers instead.
    if (evt.useFavicon && evt.organizerHasFavicon) {
        return evt.organizerFaviconUrl;
    } else {
        if (new Date(evt.dateStart) < window.now) {
            return "resources/images/eventMarkerGray.png";
        } else {
            return "resources/images/eventMarkerLogo.png";
        }
    }
}

window.now = new Date();
