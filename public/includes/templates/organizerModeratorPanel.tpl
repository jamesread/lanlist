{*
 * The moderator panel for one organizer, shared by the random queue (moderation.tpl, moderationContext=queue)
 * and the organizer page (viewOrganizer.tpl, moderationContext=organizer). Data comes from
 * lanlistPrepareOrganizerModeratorPanel(); quick-moderation.js and inline-edit.js save the inline parts.
 *}
{if $moderationContext|default:'organizer' == 'queue'}{assign var="moderationReturn" value="random"}{else}{assign var="moderationReturn" value="organizer"}{/if}
<div class = "organizer-moderator-panel">

<div class = "quick-moderation-actions quick-moderation-toolbar">
	{if !$organizer.assumedStale}
	<form method = "post" action = "{url to="api.organizer.stale" id=$organizer.id}" class = "quick-moderation-stale" onsubmit = "return window.confirm('Mark {$organizer.title|escape:'javascript'|escape:'html'} as stale? It leaves the random queue until someone edits it.')">
		{csrf}
		<input type = "hidden" name = "return" value = "{$moderationReturn}" />
		<button type = "submit">Mark organizer stale</button>
	</form>
	{/if}
	<a href = "formHandler.php?formClazz=FormEditOrganizer&amp;formEditOrganizer-id={$organizer.id}">Edit organizer</a>
	<a href = "formHandler.php?formClazz=FormNewEvent&amp;formNewEvent-organizer={$organizer.id}">Create new event</a>
</div>

<dl>
	<dt>ID</dt>
	<dd>{$organizer.id}</dd>

	<dt>Published</dt>
	<dd>
	{include file='organizerInlinePublished.tpl' organizer=$organizer canPublishOrganizer=$canPublishOrganizer}
	</dd>

	<dt>Website URL</dt>
	<dd>{if !empty($organizer.websiteUrl)}<a target = "_blank" rel = "noopener noreferrer" href = "{$organizer.websiteUrl|escape:'html'}">{$organizer.websiteUrl|escape:'html'}</a>{else}<em>Not set</em>{/if}</dd>

	<dt>Last checked</dt>
	<dd>
		<span data-quick-last-checked-value>{if $organizer.lastChecked}{$organizer.lastChecked|escape:'html'}{else}Never{/if}</span>
		{if $moderationContext|default:'organizer' != 'queue'}
		{include file='organizerMarkChecked.tpl' label='Mark as checked'}
		{/if}
	</dd>

	{if isset($eventNagStatus) && $eventNagStatus}
	<dt>Nag emails</dt>
	<dd>
		<p>{if $eventNagStatus.lastNaggedAt}Last nagged {$eventNagStatus.lastNaggedAt|escape:'html'}: {$eventNagStatus.lastNaggedCount} user(s).{else}Never nagged.{/if}
		{$eventNagStatus.message|escape:'html'}</p>
		{if !empty($eventNagStatus.users)}
		<ul class = "event-nag-users">
			{foreach from = $eventNagStatus.users item = nagUser}
			<li>{$nagUser.username|escape:'html'}: {if $nagUser.reason}<span class = "warn">{$nagUser.reason|escape:'html'}</span>{else}will be emailed{/if}</li>
			{/foreach}
		</ul>
		{/if}
	</dd>
	{/if}

	{if !empty($organizer.genericEmail)}
	<dt>Generic email</dt>
	<dd><a href = "formHandler.php?formClazz=FormSendEmailToUser&amp;formSendEmailToUser-email={$organizer.genericEmail|escape:'url'}">{$organizer.genericEmail|escape:'html'}</a></dd>
	{/if}

	<dt>Steam group</dt>
	<dd class = "{$organizer.steamGroupRowClass}">
	{if not empty($organizer.steamGroupUrl)}
		<a target = "_blank" rel = "noopener noreferrer" href = "{$organizer.steamGroupHref}">{$organizer.steamGroupUrl|escape:'html'}</a>
		{if $organizer.steamGroupRowClass eq 'warn'}
			<em>&nbsp;(Does not match typical Steam URLs — verify manually.)</em>
		{/if}
	{else}
		<em>Not set</em>
	{/if}
	</dd>

	<dt>Discord invite</dt>
	<dd class = "{$organizer.discordInviteRowClass}" data-inline-row-class-target>
	{include file='organizerInlineDiscordInvite.tpl' organizer=$organizer}
	</dd>

	<dt>Banner logo</dt>
	<dd class = "{$organizer.logoRowClass}" data-quick-banner-row>
		<img src = "resources/images/organizer-logos/{$organizer.id}.jpg" alt = "Organizer banner" class = "quick-moderation-banner" data-quick-banner-image{if !$organizer.logoFileExists} hidden{/if} />
		{if !$organizer.logoFileExists}
		<em data-quick-banner-missing>Missing file (expected resources/images/organizer-logos/{$organizer.id}.jpg)</em>
		{/if}
		<form method = "post" enctype = "multipart/form-data" action = "{url to="api.organizer.banner" id=$organizer.id}" class = "quick-moderation-banner-form" data-quick-banner-form>
			{csrf}
			<div class = "organizer-banner-paste-zone" tabindex = "0" role = "region" aria-label = "Paste a new banner image from the clipboard" data-quick-banner-paste>
				<span class = "organizer-banner-paste-hint">Click here and paste an image to replace the banner, or</span>
				<label class = "quick-moderation-file">choose a file <input type = "file" name = "banner" accept = "image/png,image/jpeg,image/gif" /></label>
				<noscript><button type = "submit">Upload</button></noscript>
			</div>
			<p class = "organizer-banner-paste-status" data-quick-banner-status hidden></p>
		</form>
	</dd>

	<dt>LPPS feed</dt>
	<dd>
	<p class = "subtle"><a href = "lpps.php">About LPPS</a> (optional; manual event entry is always supported.)</p>
	{if not empty($organizer.lppsUrl)}
		<a target = "_blank" rel = "noopener noreferrer" href = "{$organizer.lppsUrl|escape:'html'}">{$organizer.lppsUrl|escape:'html'}</a>
	{else}
		<em>Not set</em>
	{/if}
	{if !empty($organizer.lppsAdminDisabled)}
		<p class = "warn"><strong>LPPS crawl disabled by admin.</strong></p>
	{elseif !empty($organizer.lppsUrl)}
		<p><em>Eligible for LPPS crawl when the job is enabled.</em></p>
	{/if}
	{if $organizer.lppsLastCrawl}
		<p class = "organizer-moderator-panel__gap"><strong>Last LPPS crawl:</strong> {$organizer.lppsLastCrawl|escape:'html'}
		{if $organizer.lppsCrawlSuccess === null}
			&mdash; <em>success unknown</em>
		{elseif $organizer.lppsCrawlSuccess}
			&mdash; <span>success</span>
		{else}
			&mdash; <span class = "bad">failed</span>
		{/if}
		</p>
		{if !empty($organizer.lppsCrawlResult)}
		<p><strong>Result:</strong> {$organizer.lppsCrawlResult|escape:'html'}</p>
		{/if}
	{else}
		<p class = "organizer-moderator-panel__gap"><em>Never crawled.</em></p>
	{/if}
	</dd>

	<dt>Favicon</dt>
	<dd class = "{$organizer.faviconRowClass}">
	<p><strong>Collect favicon from website:</strong> {if $organizer.useFaviconEnabled}yes{else}no{/if}</p>
	{if !empty($organizer.faviconRefetch)}<p><strong>Refetch on next crawl:</strong> yes</p>{/if}
	{if $organizer.faviconFileExists}
		<img src = "resources/images/organizer-favicons/{$organizer.id}.png" width = "32" height = "32" alt = "Collected favicon" />
	{else}
		<em>No favicon PNG (resources/images/organizer-favicons/{$organizer.id}.png)</em>
	{/if}
	{if $organizer.useFaviconEnabled && !$organizer.faviconFileExists}
		<p><em>Favicon collection is enabled but file is missing (job may not have run yet, or fetch failed).</em></p>
	{/if}

	{if $latestFaviconAsyncJob}
		<p class = "organizer-moderator-panel__gap"><strong>Latest OliveTin favicon job:</strong></p>
		<dl>
			<dt>Job ID</dt>
			<dd>{$latestFaviconAsyncJob.id}</dd>
			<dt>Status</dt>
			<dd>{$latestFaviconAsyncJob.status|escape:'html'}</dd>
			<dt>OliveTin tracking</dt>
			<dd>{if !empty($latestFaviconAsyncJob.execution_tracking_id)}{assign var="oliveTinUrl" value=$latestFaviconAsyncJob.execution_tracking_id|oliveTinExecutionUrl}{if $oliveTinUrl}<a href = "{$oliveTinUrl|escape:'html'}" target = "_blank" rel = "noopener noreferrer">{$latestFaviconAsyncJob.execution_tracking_id|escape:'html'}</a>{else}{$latestFaviconAsyncJob.execution_tracking_id|escape:'html'}{/if}{else}<em>Awaiting dispatch or not yet confirmed</em>{/if}</dd>
			<dt>Queued</dt>
			<dd>{$latestFaviconAsyncJob.created_at|escape:'html'}</dd>
			<dt>Accepted by OliveTin</dt>
			<dd>{if !empty($latestFaviconAsyncJob.started_at)}{$latestFaviconAsyncJob.started_at|escape:'html'}{else}&mdash;{/if}</dd>
			<dt>Finished</dt>
			<dd>{if !empty($latestFaviconAsyncJob.finished_at)}{$latestFaviconAsyncJob.finished_at|escape:'html'}{else}&mdash;{/if}</dd>
			{if !empty($latestFaviconAsyncJob.error_message)}
			<dt>Note</dt>
			<dd class = "warn">{$latestFaviconAsyncJob.error_message|escape:'html'}</dd>
			{/if}
			{if !empty($latestFaviconAsyncJob.metadataDecoded.enqueuedByUserId)}
			<dt>Queued by user id</dt>
			<dd>{$latestFaviconAsyncJob.metadataDecoded.enqueuedByUserId}</dd>
			{/if}
		</dl>
	{/if}

	{if $organizer.useFaviconEnabled && !$hasActiveFaviconAsyncJob && !empty($organizer.websiteUrl)}
	<form method = "post" action = "{url to="api.organizer.faviconFetch" id=$organizer.id}" class = "organizer-moderator-panel__gap">
		{csrf}
		<button type = "submit">Queue favicon fetch (async via OliveTin)</button>
	</form>
	{elseif $organizer.useFaviconEnabled && $hasActiveFaviconAsyncJob}
		<p class = "organizer-moderator-panel__gap"><em>A favicon queue job is already pending or processing for this organizer.</em></p>
	{/if}
	</dd>
</dl>

</div>
