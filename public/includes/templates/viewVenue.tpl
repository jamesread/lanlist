<h1 class = "pageTitle">Venue: {$venue.title}</h1>

<div class = "paralellContainer">
	<h3>Location</h3>
	{if $venueAddress != ''}<p><strong>Address</strong>: {$venueAddress}</p>{/if}
	<p><strong>lat</strong>: {$venue.lat}</p>
	<p><strong>lng</strong>: {$venue.lng}</p>
	<p><strong>Country</strong>: <a href = "{url to=events mode=country country=$venue.country}" title = "LAN Parties in {$venue.country}">{if $venue.countryFlagHtml != ''}{$venue.countryFlagHtml nofilter} {/if}{$venue.country}</a></p>
</div>

<div class = "paralellContainer">
	<h3>Events at this venue...</h3>
{if $eventsAtVenue|@count eq 0}
	<p>There are no future events planned at this venue.</p>
{else}
	<ul>
	{foreach from = $eventsAtVenue item = "event"}
		<li><a href = "{url to=event id=$event.id title=$event.title}">{$event.title}</a>, {$event.dateStartHuman}</li>
	{/foreach}
	</ul>
{/if}
	<a rel = "nofollow" href = "formHandler.php?formClazz=FormNewEvent&formNewEvent-venue={$venue.id}">Create event</a>

{if !empty($associatedOrganizers)}
	<h3>Organizers that use this venue</h3>
	{foreach from = $associatedOrganizers item = $event}
	<a href = "{url to=organizer id=$event.organizer title=$event.organizerTitle}">{$event.organizerTitle}</a>
	{/foreach}
	{/if}
</div>

<div id = "map" style = "width: 100%; height: 600px;border: 1px solid LightGray;" >
	<noscript>
		<p>There should be a map here, but you dont have javascript...</p>
	</noscript>
</div>

<script type = "text/javascript">
	renderMap();

	addMarker({$venue.lat}, {$venue.lng}, {$venue.title|json nofilter}, null, false, true);
</script>
