{*
 * An organizer's associated users (fetchOrganizerAssociatedUsers()) and generic email. Shared by the
 * organizer page and the random moderation queue. Needs associatedUsers and userlist (may see user pages).
 *}
<h3>Associated users</h3>

<p>There are {$associatedUsers|@count} associated user(s).</p>

<ul>
	{foreach from = $associatedUsers item = user}
		{if $userlist}
	<li><a href = "{url to=user id=$user.id}">{$user.username}</a>, Last login: {$user.lastLogin}</li>
		{else}
	<li>{$user.username}</li>
		{/if}
	{/foreach}
</ul>

{if !empty($organizer.genericEmail)}
	<a href = "formHandler.php?formClazz=FormSendEmailToUser&amp;formSendEmailToUser-email={$organizer.genericEmail|escape:'url'}">{$organizer.genericEmail|escape:'html'}</a>
{/if}
