<h1 class = "pageTitle">Event: {$event.eventTitle}</h1>

{if $event.published eq 0}
<p class = "alert">This event is not published, an admin will approve it soon.</p>
{/if}

{if $event.eventStatus == 'https://schema.org/EventCancelled'}
<p class = "alert">This event has been cancelled.</p>
{elseif $event.eventStatus == 'https://schema.org/EventPostponed'}
<p class = "alert">This event has been postponed.</p>
{/if}

<div class = "paralellContainer">
	<h3>Basics</h3>

	<strong>Organizer: </strong> {if empty($event.organizerId)}???{else}{if $event.useFavicon}<img class = "imageIcon favicon" src = "{$event.organizerFaviconUrl}" width = "16" height = "16" alt = "" decoding = "async" /> {/if}<a href = "{url to=organizer id=$event.organizerId title=$event.organizerTitle}">{$event.organizerTitle|default:"???"}</a>{/if}<br />
	<strong>Event website: </strong> {$event.website|externUrlOr:"None" nofilter}	<br /><br />

	{include file = 'organizerSteamDiscordRow.tpl' orgTitle = $event.organizerTitle steamGroupUrl = $event.steamGroupUrl steamGroupHref = $event.steamGroupHref discordInviteUrl = $event.discordInviteUrl discordInviteHref = $event.discordInviteHref showOrganizerSteamNone = 0}

	<br />
	<ul class = "property-list">
		<li>
			<img src = "resources/images/svg/calendar.svg" alt = "" /><strong>Dates: </strong> {$event.dateStartHuman} - {$event.dateFinishHuman}
		</li>
		<li>
			<img src = "resources/images/svg/people.svg" alt = "" /><strong>Number of seats: </strong> {if $event.numberOfSeats < 1}Unknown{else}{$event.numberOfSeats}{/if}
		</li>
		<li>
			<img src = "resources/images/svg/age.svg" alt = "" /><strong>Age restrictions: </strong> {if $event.ageRestrictions == ''}Not known{else}{$event.ageRestrictions}{/if}
		</li>
	</ul>

	<h3>Tickets</h3>

	{if $ticketStatusLabel || $event.ticketUrl}
	<p class = "ticket-sales">
		{if $ticketStatusLabel}<strong>{$ticketStatusLabel}</strong>{/if}
		{if $event.ticketUrl}{if $ticketStatusLabel} &middot; {/if}<strong>Tickets: </strong> {$event.ticketUrl|externUrlOr:"" nofilter}{/if}
	</p>
	{/if}

	{if empty($event.tickets)}
	{if $hasTicketInformation}
	<strong>On door: </strong> {if $event.priceOnDoor == 0}Not Applicable{else}{$event.priceOnDoor|floatToMoney:$event.currency nofilter}{/if} <br />
	<strong>In advance: </strong> {$event.priceInAdv|floatToMoney:$event.currency nofilter} <br /><br />
	{elseif !$ticketStatusLabel && !$event.ticketUrl}
	<p>No information about tickets yet, check the event website or check back here soon!</p>
	{/if}
	{else}
	    {if count($event.tickets) eq 1 && $event.tickets[0].cost == 0}
		<p>Tickets are free for this event!</p>
		{else}
			<ul>
			{foreach from = $event.tickets item = ticket}
				<li><strong>{$ticket.title}:</strong> {$ticket.cost} {$ticket.currency}
				{if $canEditEvent}<a rel = "nofollow" href = "formHandler.php?formClazz=FormEditTicket&editTicket-id={$ticket['id']}">Edit Ticket</a>{/if}
				</li>
			{/foreach}
			</ul>
		{/if}
	{/if}
	
	{if $canEditEvent}
	<a rel = "nofollow" href = "formHandler.php?formClazz=FormAddTicket&addticket-eventId={$event['id']}">Add ticket</a>
	{/if}

	{if $isModerator && ($canSilenceTicketWarning || $ticketWarningSilenced)}
	<p>
		{if $ticketWarningSilenced}
			Ticket warning silenced for {$ticketWarningSilencedDaysRemaining} more day{if $ticketWarningSilencedDaysRemaining != 1}s{/if} (until {$ticketWarningSilencedUntil}).
		{else}
			{action_button to="api.event.ticketsNotReleased" id=$event.id return=event label="Mark tickets not yet released"}
		{/if}
	</p>
	{/if}

	{if $event.blurb}
	<h3>Additional details</h3>
	{$event.blurb|default:"Nothing"|stripslashes|htmlify nofilter} 
	{/if}

	{include file = 'sourceAttribution.tpl' source = $eventSource}
</div>

<div class = "paralellContainer">
	<h3>Venue</h3>
	<a href = "{url to=venue id=$event.venueId}">{$event.venueTitle|default:"???"}</a> <br />
	{if $venueAddress != ''}{$venueAddress} <br />{/if}
	{if $event.country != ''}
	<strong>Country: </strong><a href = "{url to=events mode=country country=$event.country}" title = "LAN Parties in {$event.country}">{if $event.countryFlagHtml != ''}{$event.countryFlagHtml nofilter} {/if}{$event.country}</a><br />
	{/if}

	<br />

	<h3>Facilities</h3>
	<ul class = "property-list">
		<li>
			<img src = "resources/images/svg/sleep.svg" alt = "" /><strong>Sleeping: </strong> {$event.sleeping|lookupField:'sleeping'}
		</li>
		<li>
			<img src = "resources/images/svg/shower.svg" alt = "" /><strong>Showers?: </strong> {$event.showers|lookupField:'showers'}
		</li>
		<li>
			<img src = "resources/images/svg/smoking.svg" alt = "" /><strong>Smoking policy: </strong> {$event.smoking|lookupField:'smoking'} 
		</li>
		<li>
			<img src = "resources/images/svg/alcohol.svg" alt = "" /><strong>Alcohol policy: </strong> {$event.alcohol|lookupField:'alcohol'} 
		</li>
		<li>
			<img src = "resources/images/svg/network.svg" alt = "" /><strong>Network connection: </strong> {$event.networkMbpsHuman|default:"None"}
		</li>

		<li>
			<img src = "resources/images/svg/network.svg" alt = "" /><strong>Internet connection: </strong> {$event.internetMbpsHuman|default:"None"}
		</li>
	</ul>
	</div>

<hr />

{if $event.venueId eq ""} 
	<p><span class = "karmaBad">We dont know where this event is!</span> If we did, there would be a nice map here now... sorry about that.</p>
{else}
	<div id = "map" style = "width: 100%; height: 600px;border: 1px solid LightGray;" >
		<noscript>There should be a map here, but you dont have javascript...</noscript>
	</div>

	<script type = "text/javascript">
		renderMap();

		{foreach from = $markers item = "marker"} 
			{$marker nofilter}
		{/foreach}

	</script>
{/if}
