<h1 class = "pageTitle">Unsubscribe</h1>
{if $contactEmail === null}
	<p>This unsubscribe link isn't valid. It may have been copied incompletely: try the link in the email again, or reply to the email and we'll remove the address by hand.</p>
{elseif $contactEmail.suppressed}
	<p>Done: <strong>{$contactEmail.email}</strong> won't get any more emails from us about organizer listings.</p>
	<p>If you'd also like the address deleted, reply to the email or see our <a href = "{url to=privacy}">privacy policy</a>.</p>
{else}
	<p>Stop all emails from us about organizer listings to <strong>{$contactEmail.email}</strong>?</p>
	<form method = "post" action = "{url to="unsubscribe"}">
		<input type = "hidden" name = "t" value = "{$token}" />
		<button type = "submit">Unsubscribe</button>
	</form>
{/if}
