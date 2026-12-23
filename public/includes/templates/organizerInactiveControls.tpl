{*
 * For the organizer's own users: say it isn't planning more events (marks it inactive, which stops the
 * "add your upcoming events" emails), or that it's back. Linked from the nag email as #inactive.
 * Needs organizerInactiveControl: 'inactive' (can mark inactive), 'active' (can mark active), or unset.
 *}
{if !empty($organizerInactiveControl)}
<div id = "inactive" class = "organizer-inactive-controls">
	{if $organizerInactiveControl == 'inactive'}
	<p>Not planning any more events for a while? Mark {$organizer.title|escape:'html'} as inactive and we'll stop reminding you to add events. You can mark it active again at any time.</p>
	<form method = "post" action = "{url to="api.organizer.inactive" id=$organizer.id}" onsubmit = "return window.confirm('Mark {$organizer.title|escape:'javascript'|escape:'html'} as inactive? Visitors will see it is not running events at the moment.')">
		{csrf}
		<button type = "submit">We're not planning more events: mark as inactive</button>
	</form>
	{else}
	<p>Running events again? Mark {$organizer.title|escape:'html'} as active.</p>
	<form method = "post" action = "{url to="api.organizer.active" id=$organizer.id}">
		{csrf}
		<button type = "submit">We're back: mark as active</button>
	</form>
	{/if}
</div>
{/if}
