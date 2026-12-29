<html>

<body>

<p>Hey {$username},</p>

{if $approved}
<p>Your request to join <a href="{url to=organizer id=$organizerId title=$organizerTitle absolute=true}">{$organizerTitle}</a> has been <strong>approved</strong>.</p>

<p>You can now edit the organizer's page and add events for it from your <a href="{$siteBaseUrl}/account.php">account page</a>.</p>
{else}
<p>Your request to join <a href="{url to=organizer id=$organizerId title=$organizerTitle absolute=true}">{$organizerTitle}</a> was <strong>not approved</strong>.</p>

<p>If you think this is a mistake, reply to this email and tell us how you're involved with {$organizerTitle}, and we'll take another look. You can still add your own events from your <a href="{$siteBaseUrl}/account.php">account page</a>.</p>
{/if}

</body>

</html>
