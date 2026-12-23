<html>

<body>

<p>Hey {$user.username|escape:'html'},</p>

<p>
<strong>{$organizer.title|escape:'html'}</strong> doesn't have any upcoming events listed on
<a href="{$siteBaseUrl|escape:'html'}/">{$siteTitle|escape:'html'}</a> at the moment.
{if !empty($lastEvent)}
The last one we know of was <strong>{$lastEvent.title|escape:'html'}</strong>{if !empty($lastEventDate)} on {$lastEventDate|escape:'html'}{/if}.
{/if}
</p>

<p>
If you have dates for your next LAN party, it only takes a minute to add them. Players use {$siteTitle|escape:'html'} to find LAN parties near them.
</p>

<p>
<a href="{$addEventUrl|escape:'html'}">Add your next event</a>
&nbsp;·&nbsp;
<a href="{$organizerUrl|escape:'html'}">View your organizer page</a>
&nbsp;·&nbsp;
<a href="{$editOrganizerUrl|escape:'html'}">Update your organizer details</a>
</p>

<p>
Can't log in? <a href="{$passwordResetUrl|escape:'html'}">Reset your password</a>, or just reply to this email and we'll sort out your account.
</p>

<p>
If your events are listed on your own website, you can also publish a <a href="{$lppsUrl|escape:'html'}">LAN Party Publishing Standard (LPPS)</a> feed, and we'll pick up new events automatically.
</p>

<p>
Not planning another event for a while? No problem: thanks for listing with us.
<a href="{$inactiveUrl|escape:'html'}">Mark {$organizer.title|escape:'html'} as inactive</a> on its page and we'll stop reminding you until it's active again.
</p>

</body>

</html>
