<h2>Users</h2>

<p>Click a column heading to sort. Sorted by last login, most recent first.</p>

<table class = "sortable">
	<thead>
		<tr>
			<th>Username</th>
			<th>Group</th>
			<th data-sort-default = "desc">Last Login</th>
			<th>Registered</th>
			<th>Organizer</th>
		</tr>
	</thead>
	<tbody>
		{foreach from = $listUsers item = "itemUser"}
		<tr>
			<td><a href = "{url to=user id=$itemUser.id}">{$itemUser.username}</a></td>
			<td>{$itemUser.groupTitle}</td>
			<td data-sort-value = "{$itemUser.lastLogin|escape:'html'}" title = "{$itemUser.lastLogin|escape:'html'}">{$itemUser.lastLogin|relative_date:'Never'}</td>
			<td data-sort-value = "{$itemUser.registered|escape:'html'}">{$itemUser.registered}</td>
			<td>{if $itemUser.organization}<a href = "{url to=organizer id=$itemUser.organization title=$itemUser.organizationTitle}">{$itemUser.organizationTitle}</a>{/if}</td>
		</tr>
		{/foreach}
	</tbody>
</table>
