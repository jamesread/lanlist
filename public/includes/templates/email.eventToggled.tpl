<html>

<body>

<p>Hey {$user.username}.</p>

<p>This is an automated notification, just to let you know your event "{$event.eventTitle}" has been changed to {if $event.published}published{else}unpublished{/if}</strong>.</p>

<p>It was changed by <strong>{$publisherUsername}</strong>.<p>

<p>View your event here: <a href = "{url to=event id=$event.id title=$event.eventTitle absolute=true}">{$event.eventTitle}</a><p>

</body>

</html>
