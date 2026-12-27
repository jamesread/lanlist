<h1 class = "pageTitle">Venues</h1>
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
			<td><a href = "{url to=events mode=country country=$itemVenue.country}" title = "LAN Parties in {$itemVenue.country}">{if $itemVenue.countryFlagHtml != ''}{$itemVenue.countryFlagHtml nofilter} {/if}{$itemVenue.country}</a></td>
		</tr>
	{/foreach}
	</tbody>
</table>
