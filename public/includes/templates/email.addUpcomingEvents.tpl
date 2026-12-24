<html>

<body>

<p>Hey {$user.username},</p>

<p>
<strong>{$organizer.title}</strong> doesn't have any upcoming events listed on
<a href="{$siteBaseUrl}/">{$siteTitle}</a> at the moment.
{if !empty($lastEvent)}
The last one we know of was <strong>{$lastEvent.title}</strong>{if !empty($lastEventDate)} on {$lastEventDate}{/if}.
{/if}
</p>

<p>
If you have dates for your next LAN party, it only takes a minute to add them. Players use {$siteTitle} to find LAN parties near them.
</p>

<p>
<a href="{$addEventUrl}">Add your next event</a>
&nbsp;·&nbsp;
<a href="{$organizerUrl}">View your organizer page</a>
&nbsp;·&nbsp;
<a href="{$editOrganizerUrl}">Update your organizer details</a>
</p>

<p>
Can't log in? <a href="{$passwordResetUrl}">Reset your password</a>, or just reply to this email and we'll sort out your account.
</p>

<p>
If your events are listed on your own website, you can also publish a <a href="{$lppsUrl}">LAN Party Publishing Standard (LPPS)</a> feed, and we'll pick up new events automatically.
</p>

<p>
Not planning another event for a while? No problem: thanks for listing with us.
<a href="{$inactiveUrl}">Mark {$organizer.title} as inactive</a> on its page and we'll stop reminding you until it's active again.
</p>

</body>

</html>
