<h2>Venues</h2>
<p>These venues are halls, rooms and places that host LAN Parties. You can view venues by country below, or <a href = "{url to=events mode=country}">browse upcoming LAN parties by country</a>.</p>

<table class = "sortable">
	<thead>
		<tr>
			<th>Venue name</th>
			<th># of upcoming events</th>
			<th>Country</th>
		</tr>
	</thead>

	<tbody>
	{foreach from = $listVenues item = "itemVenue"}
		<tr>
			<td><a href = "{url to=venue id=$itemVenue.id}">{$itemVenue.title}</a></td>
			<td>{$itemVenue.upcommingEvents}</td>
			<td><a href = "{url to=events mode=country country=$itemVenue.country}" title = "LAN Parties in {$itemVenue.country|escape}">{if $itemVenue.countryFlagHtml != ''}{$itemVenue.countryFlagHtml nofilter} {/if}{$itemVenue.country|escape}</a></td>
		</tr>
	{/foreach}
	</tbody>
</table>
