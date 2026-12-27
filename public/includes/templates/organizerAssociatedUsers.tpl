{*
 * An organizer's associated users (fetchOrganizerAssociatedUsers()) and generic email. Shared by the
 * organizer page and the random moderation queue. Needs associatedUsers and userlist (may see user pages); showDormant labels dormant users (moderators).
 *}
<h3>Associated users</h3>

<p>There are {$associatedUsers|@count} associated user(s).</p>

<ul>
	{foreach from = $associatedUsers item = user}
		{if $userlist}
	<li><a href = "{url to=user id=$user.id}">{$user.username}</a>, Last login: {$user.lastLogin}{if !empty($showDormant) && !empty($user.dormant)} <span class = "warn" title = "No login for 3+ years: not sent nag emails">dormant</span>{/if}</li>
		{else}
	<li>{$user.username}{if !empty($showDormant) && !empty($user.dormant)} <span class = "warn" title = "No login for 3+ years: not sent nag emails">dormant</span>{/if}</li>
		{/if}
	{/foreach}
</ul>

{if !empty($organizer.genericEmail)}
	<a rel = "nofollow" href = "formHandler.php?formClazz=FormSendEmailToUser&amp;formSendEmailToUser-email={$organizer.genericEmail|escape:'url'}">{$organizer.genericEmail}</a>
{/if}
