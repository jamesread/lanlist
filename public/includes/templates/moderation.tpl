{* The random organizer queue (moderation-rando.php): the shared moderator panel, then the organizer's events. *}
{include file='organizerHeading.tpl' linkTitle=true}

{if $organizer.assumedStale}
<p class = "bad">This organizer has been marked as stale. Please review its information.</p>
{/if}

{include file='organizerModeratorPanel.tpl' moderationContext='queue'}

{include file='organizerAssociatedUsers.tpl'}

<h3>Upcoming events</h3>

{if $organizer.futureEvents|@count == 0}
	<p class = "bad">No future events found.</p>
	{include file='organizerMarkChecked.tpl' label='No events — mark as checked' moderationReturn='random'}
{else}
	<table>
	<thead>
		<tr>
			<th>Date</th>
			<th>Title</th>
			<th>Venue</th>
			<th>Created By</th>
			<th>Actions</th>
		</tr>
	</thead>
	<tbody>
	{foreach from = $organizer.futureEvents item = event}
		<tr>
		<td>{$event.dateStart}</td>
		<td><a href = "{url to=event id=$event.id title=$event.title}">{$event.title}</a></td>
		<td>
		{if !empty($event.venueId)}
			<a href = "{url to=venue id=$event.venueId}">{$event.venueTitle}</a>
		{else}
			<span class = "subtle">No venue</span>
		{/if}
		</td>
		<td>created by <a href = "{url to=user id=$event.uid}">{$event.username}</a></td>
		<td>
		{action_button to="api.event.clone" id=$event.id label=Clone}
		|
		<a rel = "nofollow" href = "formHandler.php?formClazz=FormEditEvent&amp;formEditEvent-id={$event.id}">Edit</a>
		</td>
		</tr>
	{/foreach}
	</tbody>
	</table>
{/if}

<h3>Past events</h3>

{if $organizer.pastEvents|@count == 0}
	<p class = "subtle">No past events.</p>
{else}
	<table>
	<thead>
		<tr>
			<th>Date</th>
			<th>Title</th>
			<th>Venue</th>
			<th>Created By</th>
			<th>Actions</th>
		</tr>
	</thead>
	<tbody>
	{foreach from = $organizer.pastEvents item = event}
		<tr class = "subtle">
		<td>{$event.dateStart}</td>
		<td><a href = "{url to=event id=$event.id title=$event.title}">{$event.title}</a></td>
		<td>
		{if !empty($event.venueId)}
			<a href = "{url to=venue id=$event.venueId}">{$event.venueTitle}</a>
		{else}
			<span class = "subtle">No venue</span>
		{/if}
		</td>
		<td>created by <a href = "{url to=user id=$event.uid}">{$event.username}</a></td>
		<td>
		{action_button to="api.event.clone" id=$event.id label=Clone}
		|
		<a rel = "nofollow" href = "formHandler.php?formClazz=FormEditEvent&amp;formEditEvent-id={$event.id}">Edit</a>
		</td>
		</tr>
	{/foreach}
	</tbody>
	</table>
{/if}
