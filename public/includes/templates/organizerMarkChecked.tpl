{*
 * "Mark as checked" (no events to add) for one organizer: saves in place via quick-moderation.js, and
 * still works as a plain form without JavaScript. Used once per page: in the random queue's Upcoming events
 * section, or in the organizer page's moderator panel. Params: label, moderationReturn.
 *}
<form method = "post" action = "{url to="api.organizer.lastChecked" id=$organizer.id}" class = "quick-moderation-mark-checked" data-quick-last-checked-form>
	{csrf}
	<input type = "hidden" name = "return" value = "{$moderationReturn|default:'organizer'}" />
	<button type = "submit">{$label}</button>
</form>
<p class = "quick-moderation-status" data-quick-last-checked-status hidden></p>
