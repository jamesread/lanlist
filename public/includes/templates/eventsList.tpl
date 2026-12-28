<div>
	<h1 class = "pageTitle">{if $eventsListMode == 'country' && $eventsListCountry != ''}LAN Parties in {$eventsListCountry}{elseif $eventsListMode == 'country'}Upcoming LAN parties by country{else}LAN Parties in a list...{/if}</h1>

	{if $eventsListMode == 'country' && $eventsListCountry != ''}
	<p class="eventsList-countryIntro">
		There {if $eventsListCountryStats.organizerCount == 1}is{else}are{/if} {$eventsListCountryStats.organizerCount} organizer{if $eventsListCountryStats.organizerCount != 1}s{/if},
		{$eventsListCountryStats.pastEventCount} past event{if $eventsListCountryStats.pastEventCount != 1}s{/if}
		and {$eventsListCountryStats.upcomingEventCount} upcoming event{if $eventsListCountryStats.upcomingEventCount != 1}s{/if}
		in {if $eventsListCountryFlagHtml != ''}<span class="eventsList-countryFlag" aria-hidden="true">{$eventsListCountryFlagHtml nofilter}</span> {/if}{$eventsListCountry}.
	</p>
	{if $eventsListCountryRelatedSites|@count > 0}
	<p class="eventsList-countryIntro">
		{$eventsListCountry} has {$eventsListCountryRelatedSites|@count} event list{if $eventsListCountryRelatedSites|@count != 1}s{/if} on other sites, check out:
		{foreach from=$eventsListCountryRelatedSites item="relatedSite" name="relatedSites"}
		{if !$smarty.foreach.relatedSites.first}, {/if}<a href="{$relatedSite.url}" target="_blank" rel="noopener noreferrer">{$relatedSite.title}</a>
		{/foreach}.
	</p>
	{/if}
	{/if}

	{if $eventsListMode == 'country' && $eventsListCountry != '' && $listEvents|@count == 0}
	<div class="eventsList-countryEmptyCallout">
		<p class="eventsList-countryEmptyCallout-lead">
			{if $eventsListCountryFlagHtml != ''}<span class="eventsList-countryFlag" aria-hidden="true">{$eventsListCountryFlagHtml nofilter}</span> {/if}No upcoming LAN parties in {$eventsListCountry} right now.
		</p>
		<p>Know of one coming up? It only takes a minute to help the community — add the event to lanlist so others can find it.</p>
		{if not $isLoggedIn}
		<p><a href="{url to=register}">Create an account</a> or <a href="{url to=login}">log in</a>, then use the add-event form on your profile.</p>
		{else}
		<p><a rel = "nofollow" href="formHandler.php?formClazz=FormNewEvent">Add an event in {$eventsListCountry}</a> — pick a venue in that country, or add a new venue if needed.</p>
		{/if}
		<p class="eventsList-countryEmptyCallout-footnote">Not sure how, or organising something yourself? <a href="{url to=contact}">Get in touch</a> and we&rsquo;ll help.</p>
	</div>
	{else}
	<table class = "sortable">
		<thead>
			<tr>
				<th>Organizer</th>
				<th class = "collapseable">Venue</th>
				{if !($eventsListMode == 'country' && $eventsListCountry != '')}
				<th class = "collapseable">Country</th>
				{/if}
				<th>Event</th>
				<th>Start date</th>
				<th class = "collapseable">Number of Seats</th>
			</tr>
		</thead>

		<tbody>
		{foreach from = $listEvents item = "itemEvent"}
		<tr>
			<td><a href = "{url to=organizer id=$itemEvent.organizerId title=$itemEvent.organizerTitle}">{$itemEvent.organizerTitle}</a></td>
			<td class = "collapseable">{$itemEvent.venueTitle}</td>
			{if !($eventsListMode == 'country' && $eventsListCountry != '')}
			<td class = "collapseable"><a href = "{url to=events mode=country country=$itemEvent.country}" title = "LAN Parties in {$itemEvent.country}">{if $itemEvent.countryFlagHtml != ''}{$itemEvent.countryFlagHtml nofilter} {/if}{$itemEvent.country}</a></td>
			{/if}
			<td><a href = "{url to=event id=$itemEvent.id title=$itemEvent.title}">{$itemEvent.title}</a></td>
			<td>{$itemEvent.dateStartHuman}</td>
			<td class = "collapseable">{$itemEvent.numberOfSeats}</td>
		</tr>
		{/foreach}
		</tbody>
	</table>
	{/if}

	{if $eventsListMode == 'country' && $eventsListCountry != ''}
	<h3>Past LAN Parties in {$eventsListCountry}</h3>
	{if $listPastEvents|@count == 0}
	<p>No past LAN parties found for {$eventsListCountry|lower}.</p>
	{else}
	<table class = "sortable">
		<thead>
			<tr>
				<th>Organizer</th>
				<th class = "collapseable">Venue</th>
				<th>Event</th>
				<th>Start date</th>
				<th class = "collapseable">Number of Seats</th>
			</tr>
		</thead>
		<tbody>
		{foreach from = $listPastEvents item = "itemEvent"}
		<tr>
			<td><a href = "{url to=organizer id=$itemEvent.organizerId title=$itemEvent.organizerTitle}">{$itemEvent.organizerTitle}</a></td>
			<td class = "collapseable">{$itemEvent.venueTitle}</td>
			<td><a href = "{url to=event id=$itemEvent.id title=$itemEvent.title}">{$itemEvent.title}</a></td>
			<td>{$itemEvent.dateStartHuman}</td>
			<td class = "collapseable">{$itemEvent.numberOfSeats}</td>
		</tr>
		{/foreach}
		</tbody>
	</table>
	{/if}
	{/if}
</div>
