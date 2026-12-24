<html>

<body>

<p>Hey {$user.username},</p>

<p>This is an automated notification from <a href="{$siteBaseUrl}/">{$siteTitle}</a>.</p>

<p>
A new event for your organizer <strong>{$event.organizerTitle}</strong> was created:
<strong><a href="{$eventUrl}">{$event.eventTitle}</a></strong>.
</p>

<p>
Created by <strong>{$creatorUsername}</strong>{if $creatorSiteRole} ({$creatorSiteRole}){/if}.
</p>

{if !empty($event.published)}
<p>It is published, so it is already listed on {$siteTitle}.</p>
{/if}

<p><a href="{$eventUrl}">View event</a></p>

</body>

</html>
