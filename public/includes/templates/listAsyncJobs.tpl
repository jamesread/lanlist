<h2>Background jobs</h2>

<p class="subtle">Jobs are executed by <a href="https://github.com/OliveTin/OliveTin">OliveTin</a> (scheduled moderator newsletter, LPPS crawl, moderation favicon queue). The legacy PHP cron scheduler is no longer used.</p>

<h3>OliveTin connection</h3>
{if !$oliveTinConnection.configured}
<p class="warn">OliveTin is not configured (set <code>OLIVETIN_BASE_URL</code> and <code>OLIVETIN_API_KEY</code>).</p>
{elseif $oliveTinConnection.ok}
<p><strong>Connected</strong> to {$oliveTinConnection.baseUrl|escape:'html'} (Init RPC succeeded).</p>
<dl style="margin-top:0;">
	{if !empty($oliveTinConnection.init.pageTitle)}
	<dt>Page title</dt>
	<dd>{$oliveTinConnection.init.pageTitle|escape:'html'}</dd>
	{/if}
	{if !empty($oliveTinConnection.init.currentVersion)}
	<dt>Version</dt>
	<dd>{$oliveTinConnection.init.currentVersion|escape:'html'}{if !empty($oliveTinConnection.init.availableVersion)} (update available: {$oliveTinConnection.init.availableVersion|escape:'html'}){/if}</dd>
	{/if}
	{if !empty($oliveTinConnection.init.authenticatedUser)}
	<dt>Authenticated as</dt>
	<dd>{$oliveTinConnection.init.authenticatedUser|escape:'html'}{if !empty($oliveTinConnection.init.authenticatedUserProvider)} via {$oliveTinConnection.init.authenticatedUserProvider|escape:'html'}{/if}</dd>
	{/if}
</dl>
{else}
<p class="warn"><strong>Connection failed</strong> for {$oliveTinConnection.baseUrl|escape:'html'}: {$oliveTinConnection.error|escape:'html'}</p>
{/if}

{if $newsletterWatermark}
<p><strong>Last moderator newsletter run:</strong> {$newsletterWatermark|escape:'html'}</p>
{/if}

<h3>Email outbox</h3>
{if $emailOutboxStats === null}
<p class="subtle">Email delivery: <strong>{$emailDelivery|escape:'html'}</strong>. The <code>email_outbox</code> table does not exist yet (migration 17).</p>
{else}
<p>Email delivery: <strong>{$emailDelivery|escape:'html'}</strong>{if $emailDelivery != 'olivetin'} (emails are sent during the page load; the outbox is only used when <code>EMAIL_DELIVERY</code> is <code>'olivetin'</code>){/if}.</p>
<p>
	Pending: <strong{if $emailOutboxStats.pending > 0} class="warn"{/if}>{$emailOutboxStats.pending}</strong>{if $emailOutboxStats.oldestPending} (oldest queued {$emailOutboxStats.oldestPending|escape:'html'}){/if},
	sending: <strong>{$emailOutboxStats.sending}</strong>,
	failed: <strong{if $emailOutboxStats.failed > 0} class="bad"{/if}>{$emailOutboxStats.failed}</strong>,
	sent in the last 24 hours: <strong>{$emailOutboxStats.sentLast24h}</strong>
</p>
{if $emailOutboxProblems|@count > 0}
<table>
	<thead>
		<tr>
			<th>Outbox ID</th>
			<th>Recipient</th>
			<th>Subject</th>
			<th>Status</th>
			<th>Attempts</th>
			<th>Queued</th>
			<th>Last error</th>
			<th>Actions</th>
		</tr>
	</thead>
	<tbody>
	{foreach from=$emailOutboxProblems item="mail"}
		<tr>
			<td>{$mail.id}</td>
			<td>{$mail.recipient|escape:'html'}</td>
			<td>{$mail.subject|escape:'html'}</td>
			<td>{$mail.status|escape:'html'}{if $mail.status == 'pending' && $mail.next_attempt_at} (retry after {$mail.next_attempt_at|escape:'html'}){/if}</td>
			<td>{$mail.attempts}</td>
			<td>{$mail.created_at|escape:'html'}</td>
			<td><span class="warn">{$mail.last_error|escape:'html'}</span></td>
			<td>{if $mail.status == 'failed'}{action_button to="api.emailOutbox.retry" id=$mail.id label=Retry}{else}<span class="subtle">&mdash;</span>{/if}</td>
		</tr>
	{/foreach}
	</tbody>
</table>
{/if}
{/if}

<h3>Jobs</h3>
<table>
	<thead>
		<tr>
			<th>ID</th>
			<th>Type</th>
			<th>Organizer</th>
			<th>Status</th>
			<th>Queued</th>
			<th>Started</th>
			<th>Finished</th>
			<th>OliveTin tracking</th>
			<th>Details</th>
			<th>Actions</th>
		</tr>
	</thead>

	<tbody>
	{foreach from=$listAsyncJobs item="job"}
		<tr>
			<td>{$job.id}</td>
			<td>{$job.job_type_label|escape:'html'}</td>
			<td>
				{if not empty($job.organizer_id)}
					<a href="{url to=organizer id=$job.organizer_id title=$job.organizer_title}">#{$job.organizer_id}{if $job.organizer_title} — {$job.organizer_title|escape:'html'}{/if}</a>
				{else}
					<span class="subtle">&mdash;</span>
				{/if}
			</td>
			<td>{$job.status|escape:'html'}</td>
			<td>{$job.created_at|escape:'html'}</td>
			<td>{if $job.started_at}{$job.started_at|escape:'html'}{else}<span class="subtle">&mdash;</span>{/if}</td>
			<td>{if $job.finished_at}{$job.finished_at|escape:'html'}{else}<span class="subtle">&mdash;</span>{/if}</td>
			<td>{if $job.execution_tracking_id}{assign var="oliveTinUrl" value=$job.execution_tracking_id|oliveTinExecutionUrl}{if $oliveTinUrl}<a href="{$oliveTinUrl|escape:'html'}" target="_blank" rel="noopener noreferrer">{$job.execution_tracking_id|escape:'html'}</a>{else}{$job.execution_tracking_id|escape:'html'}{/if}{else}<span class="subtle">&mdash;</span>{/if}</td>
			<td>
				{if $job.job_type == 'email_send' && isset($job.metadataDecoded.sent)}
					{$job.metadataDecoded.sent} sent{if !empty($job.metadataDecoded.retrying)}, {$job.metadataDecoded.retrying} retrying{/if}{if !empty($job.metadataDecoded.failed)}, <span class="bad">{$job.metadataDecoded.failed} failed</span>{/if}
				{elseif !empty($job.error_message)}
					<span class="warn">{$job.error_message|escape:'html'}</span>
				{elseif !empty($job.metadataDecoded.updateCount)}
					{$job.metadataDecoded.updateCount} update(s){if $job.metadataDecoded.emailSent}, email sent{/if}
				{elseif isset($job.metadataDecoded.emailSent) && !$job.metadataDecoded.emailSent}
					No updates in window
				{else}
					<span class="subtle">&mdash;</span>
				{/if}
			</td>
			<td>{if $job.status != 'completed'}{action_button to="api.asyncJob.abandon" id=$job.id label=Abandon}{else}<span class="subtle">&mdash;</span>{/if}</td>
		</tr>
	{/foreach}
	</tbody>
</table>

{if $listAsyncJobs|@count == 0}
<p><em>No job rows yet.</em></p>
{/if}
