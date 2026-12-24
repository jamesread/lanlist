<html>

<body>

<p>Hey {$user.username},</p>

<p>This is an automated notification from <a href="{$siteBaseUrl}/">{$siteTitle}</a>.</p>

<p>
{if $entityType eq 'event'}
Your event <strong><a href="{$entityUrl}">{$entityTitle}</a></strong> was updated by <strong>{$editorUsername}</strong>.
{else}
Your organizer <strong><a href="{$entityUrl}">{$entityTitle}</a></strong> was updated by <strong>{$editorUsername}</strong>.
{/if}
</p>

{if $changes|@count gt 0}
<p>Changes:</p>
<ul>
{foreach from=$changes item=change}
	<li><strong>{$change.label}:</strong> {$change.old} &rarr; {$change.new}</li>
{/foreach}
</ul>
{/if}

<p><a href="{$entityUrl}">View {if $entityType eq 'event'}event{else}organizer{/if}</a></p>

</body>

</html>
