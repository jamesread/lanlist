{if $excludedLogEventTypeFilters|@count gt 0}
<p class = "log-active-filters">
	<strong>Hiding:</strong>
	{foreach from = $excludedLogEventTypeFilters item = "itemFilter" name = "logFilters"}
	<span class = "log-filter-tag">{$itemFilter.name} <a href = "{$itemFilter.removeUrl}" title = "Stop hiding this event type" aria-label = "Stop hiding {$itemFilter.name}">&times;</a></span>{if not $smarty.foreach.logFilters.last} {/if}
	{/foreach}
	<a class = "log-filter-clear" href = "{$logListUrlClearFilters}">Clear all</a>
</p>
{else}
<p class = "subtle log-filter-hint">Right-click an event type to hide it from this view.</p>
{/if}

<script type = "application/json" id = "log-list-config">{$logListConfigJson nofilter}</script>

<table>
	<thead>
		<tr>
			<th>priority</th>
			<th>event type</th>
			<th>user</th>
			<th>organizer</th>
			<th>timestamp</th>
			<th>content</th>
		</tr>
	</thead>

	<tbody>
	{foreach from = $listLogs item = "itemLog"}
	<tr>
		<td class = "{$itemLog.class}"><strong>{$itemLog.priority}</strong></td>
		<td>
			{if not empty($itemLog.eventType)}
			<span class = "log-event-type" data-event-type = "{$itemLog.eventType}" title = "Right-click to hide this event type">{$itemLog.eventType}</span>
			{else}
			<span class = "subtle">&mdash;</span>
			{/if}
		</td>
		<td>
			{if not empty($itemLog.relatedUser)}
				<a href = "{url to=user id=$itemLog.relatedUser}">{if $itemLog.relatedUsername}{$itemLog.relatedUsername}{else}#{$itemLog.relatedUser}{/if}</a>
			{else}
				<span class = "subtle">&mdash;</span>
			{/if}
		</td>
		<td>
			{if not empty($itemLog.relatedOrganizer)}
				<a href = "{url to=organizer id=$itemLog.relatedOrganizer title=$itemLog.relatedOrganizerTitle}">{if $itemLog.relatedOrganizerTitle}{$itemLog.relatedOrganizerTitle}{else}#{$itemLog.relatedOrganizer}{/if}</a>
			{else}
				<span class = "subtle">&mdash;</span>
			{/if}
		</td>
		<td>{$itemLog.timestamp}</td>
		<td>{$itemLog.content}</td>
	</tr>
	{/foreach}

	</tbody>
</table>

