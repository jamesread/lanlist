<h2>Join requests</h2>
<p>Be careful before approving requests, you could be granting a random person access to events they have no legitimate control over. Check the organizer website if possible.</p>

{if count($requests) eq 0}
	<p>No join requests.</p>
{else}
	<table>
		<thead>
			<tr>
				<th>ID</th>
				<th>username</th>
				<th>Organizer</th>
				<th>Organizer URL</th>
				<th>Actions</th>
			</tr>
		</thead>

		<tbody>
		{foreach from = $requests item = "request"}
			<tr>
				<td>{$request.id}</td>
				<td><a href = "{url to=user id=$request.userId}">{$request.username}</a></td>
				<td><a href = "{url to=organizer id=$request.organizerId title=$request.organizerTitle}">{$request.organizerTitle}</a></td>
				<td>{$request.organizerUrl|externUrlOr:"" nofilter}</td>
				<td>
					<form method = "post" action = "joinRequests.php" class = "inline-action-form">{csrf}<input type = "hidden" name = "action" value = "approve" /><input type = "hidden" name = "id" value = "{$request.id}" /><button type = "submit" class = "link-button">Approve</button></form>
					<form method = "post" action = "joinRequests.php" class = "inline-action-form">{csrf}<input type = "hidden" name = "action" value = "deny" /><input type = "hidden" name = "id" value = "{$request.id}" /><button type = "submit" class = "link-button">Deny</button></form>
				</td>
			</tr>
		{/foreach}
		</tbody>
	</table>
{/if}
