{if $contactEmail === null}
	<h1 class = "pageTitle">Claim a listing</h1>
	<p>This link isn't valid any more. To manage an organizer's listing, log in and use <a rel = "nofollow" href = "formHandler.php?formClazz=FormJoinOrganizer">Join an organizer</a>.</p>
{else}
	<h2>Claim {$contactEmail.organizerTitle}</h2>
	<p><a href = "{$organizerUrl}">{$contactEmail.organizerTitle}</a> is listed on lanlist.info, and nobody from it manages the listing yet. Members of an organizer can add and edit its events, update its details and add its logo.</p>
	{if $loggedIn}
		<p>Ask to manage it: a moderator checks each request (we'll mention it was claimed from the email to <strong>{$contactEmail.email}</strong>) and approves it as quickly as possible.</p>
		<form method = "post" action = "{$claimUrl}">
			{csrf}
			<input type = "hidden" name = "action" value = "claim" />
			<label for = "claim-comments">Anything we should know? (optional)</label><br />
			<textarea id = "claim-comments" name = "comments" rows = "3" cols = "60" maxlength = "2000"></textarea><br />
			<button type = "submit">Ask to manage {$contactEmail.organizerTitle}</button>
		</form>
	{else}
		<p>First <a href = "{url to=register}">create an account</a> or <a href = "{url to="login"}">log in</a>, then open the link in the email again to send your request.</p>
	{/if}
{/if}
