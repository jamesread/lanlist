{include file='organizerHeading.tpl' pageTitle=true}

<div class = "paralellContainer">
	<strong>Website: </strong> {$organizer.websiteUrl|externUrlOr:"None" nofilter}<br />
	<br />
	{include file = 'organizerSteamDiscordRow.tpl' orgTitle = $organizer.title steamGroupUrl = $organizer.steamGroupUrl steamGroupHref = $organizer.steamGroupHref discordInviteUrl = $organizer.discordInviteUrl discordInviteHref = $organizer.discordInviteHref showOrganizerSteamNone = 1}

	{if not empty($organizer.assumedStale)}
	<p class = "warn">This organizer is marked as inactive (since <strong>{$organizer.assumedStale|truncate:10:'':true}</strong>): it doesn't seem to be running events at the moment.</p>
	{/if}

	{include file='organizerInactiveControls.tpl'}

	{include file = 'sourceAttribution.tpl' source = $organizerSource}
</div>

<div class = "paralellContainer">

	{if empty($organizer.blurb)}
	<p>Not much is known about this organizer. If you are the organizer of this event, <a href = "{url to=register}">register a user account</a> and request to <a rel = "nofollow" href = "formHandler.php?formClazz=FormJoinOrganizer">join an existing organizer</a> to edit this page.</p>
	{else}
	<p>{$organizer.blurb|stripslashes|htmlify nofilter}</p>
	{/if}
</div>

<div style = "clear:both;">&nbsp;</div>

{if $isModerator}
<div class = "paralellContainer">
	<h3>Moderation</h3>
	{include file='organizerModeratorPanel.tpl' moderationContext='organizer'}
</div>
{/if}

<div class = "paralellContainer">
	<h3>Events ({$events|@count})</h3>

{if $events|@count == 0}
	<p>We don't know of any events from this organizer. </p>
	<p>Events can be added from the <a href = "account.php">account</a> page, or optionally synced via <a href = "{url to=lpps}">LPPS</a>.</p>
{else}
	<ul>
	{foreach from = $events item = event}
		<li><a href = "{url to=event id=$event.id title=$event.title}">{$event.title}</a>, {$event.dateStartHuman} {if not $event.published} - <span class = "alert">not published by admin!</span>{/if}</li>
	{/foreach}
	</ul>
{/if}
</div>

{if isset($associatedUsers)}
<div class = "paralellContainer">
	{include file='organizerAssociatedUsers.tpl'}
	<p><a href="{url to=lpps}">Lan Party Publishing Standard (LPPS)</a> — optional JSON feed to sync from your website; you can always add events manually on lanlist.</p>
</div>
{/if}

