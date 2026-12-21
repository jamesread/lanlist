<div class="box" id="events-with-issues">
	<h2>Events with issues</h2>
	<p>All issues are listed for each event. Checks for: event not published, blank event website, missing organizer, organizer not published, number of seats is 0 or not set, missing ticket prices, duration (finish − start) is 0. Unpublished events that pass every other check can be published here; an event must have an organizer before it can be published. For &ldquo;No tickets defined for event&rdquo;, moderators can mark tickets as not yet released; silenced events appear in the section below.</p>

	{if $listEventsWithIssues|@count == 0}
	<p><em>No events with issues.</em></p>
	{else}
	<table>
		<thead>
			<tr>
				<th>Event</th>
				<th>Organizer</th>
				<th>Website</th>
				<th>Issue Description</th>
			</tr>
		</thead>
		<tbody>
		{foreach from=$listEventsWithIssues item="issueEvent"}
			<tr>
				<td><a href="{url to=event id=$issueEvent.id title=$issueEvent.title}">{$issueEvent.title|escape:'html'}</a></td>
				<td><a href="{url to=organizer id=$issueEvent.organizerId title=$issueEvent.organizerTitle}">{$issueEvent.organizerTitle|escape:'html'}</a></td>
				<td><a href="{$issueEvent.website|escape:'html'}" target="_blank" rel="noopener noreferrer">{$issueEvent.website|escape:'html'}</a></td>
				<td>
					{$issueEvent.issueDescription|escape:'html'}
					{if !empty($canTogglePublished) && !empty($issueEvent.canPublish)}
						<div class="site-check-action" data-url="{url to="api.event.publish.json" id=$issueEvent.id}" data-payload='{ldelim}"id": {$issueEvent.id}, "published": 1{rdelim}'>
							<button type="button" class="site-check-action__btn">Publish</button>
							<span class="site-check-action__done" hidden></span>
							<p class="inline-edit__error" hidden></p>
						</div>
					{/if}
					{if !empty($issueEvent.ticketsMissing)}
						<div class="site-check-action" data-url="{url to="api.event.ticketsNotReleased.json" id=$issueEvent.id}" data-payload='{ldelim}"id": {$issueEvent.id}{rdelim}'>
							<button type="button" class="site-check-action__btn">Mark tickets not yet released</button>
							<span class="site-check-action__done" hidden></span>
							<p class="inline-edit__error" hidden></p>
						</div>
					{/if}
				</td>
			</tr>
		{/foreach}
		</tbody>
	</table>
	{/if}
</div>
