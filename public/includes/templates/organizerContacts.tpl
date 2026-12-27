{* An organizer's contacts (organizer_contacts.php), for moderators, contact crawlers and its members. Never public.
 * Params: organizerContacts, organizer, contactKinds, contactCanReview. *}
<div class = "paralellContainer" id = "organizer-contacts">
	<h3>Contacts ({$organizerContacts|@count})</h3>
	<p class = "subtle">Only moderators and this organizer's members see these. Approved email addresses may get one "claim your listing" invitation while the organizer has no members.</p>
	{if $organizerContacts|@count gt 0}
	<table>
		<thead><tr><th>Organizer</th><th>Contact</th><th>Found on</th><th>Added</th><th>Status</th></tr></thead>
		<tbody>
		{foreach from = $organizerContacts item = "contact"}
			{include file='organizerContactRow.tpl' contactReturn='organizer'}
		{/foreach}
		</tbody>
	</table>
	{/if}
	{if $contactCanReview}
	<form method = "post" action = "{url to="moderation.contacts"}" class = "moderator-comment-form">
		{csrf}
		<input type = "hidden" name = "action" value = "add" />
		<input type = "hidden" name = "organizerId" value = "{$organizer.id}" />
		<label for = "contact-kind">Add a contact</label>
		<select id = "contact-kind" name = "kind">{foreach from = $contactKinds key = "kind" item = "label"}<option value = "{$kind}">{$label}</option>{/foreach}</select>
		<input type = "text" name = "value" maxlength = "255" placeholder = "info@example.com" required />
		<input type = "text" name = "label" maxlength = "64" placeholder = "Label (optional)" />
		<input type = "url" name = "sourceUrl" maxlength = "1024" placeholder = "Where you found it (optional)" />
		<button type = "submit">Add</button>
	</form>
	{/if}
</div>
