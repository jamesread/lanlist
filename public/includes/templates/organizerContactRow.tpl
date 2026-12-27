{* One organizer contact as a table row, with moderator actions. Params: contact, contactKinds, contactCanReview (moderators), contactReturn ('organizer' on the organizer page). *}
<tr>
	<td>{if $contact.organizerTitle}<a href = "{url to=organizer id=$contact.organizerId title=$contact.organizerTitle}#organizer-contacts">{$contact.organizerTitle}</a>{else}#{$contact.organizerId}{/if}</td>
	<td>
		{$contactKinds[$contact.kind]|default:$contact.kind}: <strong>{$contact.value}</strong>{if $contact.label} ({$contact.label}){/if}
		{if $contact.suppressed}<br /><span class = "alert">Unsubscribed or blocked</span>{/if}
		{if $contact.lastEmailedAt}<br /><span class = "subtle">Invited {$contact.lastEmailedAt} UTC</span>{/if}
	</td>
	<td>{if $contact.sourceUrl}<a href = "{$contact.sourceUrl}" rel = "nofollow noopener noreferrer" target = "_blank">{$contact.sourceUrl|truncate:60}</a>{else}<span class = "subtle">not given</span>{/if}</td>
	<td>{$contact.addedAt} UTC{if $contact.addedByUsername}<br />by {$contact.addedByUsername}{/if}{if $contact.status neq 'pending' && $contact.reviewedByUsername}<br />{$contact.status} by {$contact.reviewedByUsername}{/if}</td>
	<td>
		{assign var="needsReview" value=($contact.status eq 'pending' || ($contact.status eq 'approved' && !$contact.reviewedBy))}
		{if $contact.status eq 'pending'}<em>Awaiting approval</em><br />{elseif $needsReview}<em>Needs review: not approved by a person yet, so it gets no email</em><br />{elseif $contact.status eq 'rejected'}<em>Rejected</em><br />{/if}
		{if $contactCanReview}
		{if ($contact.status neq 'approved' || $needsReview) && $contactCanApprove|default:false}<form method = "post" action = "{url to="moderation.contacts"}" class = "inline-action-form">{csrf}<input type = "hidden" name = "action" value = "approve" /><input type = "hidden" name = "id" value = "{$contact.id}" /><input type = "hidden" name = "return" value = "{$contactReturn}" /><button type = "submit" class = "link-button">Approve</button></form>{/if}
		{if $contact.status neq 'rejected'}<form method = "post" action = "{url to="moderation.contacts"}" class = "inline-action-form">{csrf}<input type = "hidden" name = "action" value = "reject" /><input type = "hidden" name = "id" value = "{$contact.id}" /><input type = "hidden" name = "return" value = "{$contactReturn}" /><button type = "submit" class = "link-button">Reject</button></form>{/if}
		{if $contact.kind eq 'email' && !$contact.suppressed}<form method = "post" action = "{url to="moderation.contacts"}" class = "inline-action-form">{csrf}<input type = "hidden" name = "action" value = "block" /><input type = "hidden" name = "id" value = "{$contact.id}" /><input type = "hidden" name = "return" value = "{$contactReturn}" /><button type = "submit" class = "link-button confirm-action">Reject and block</button></form>{/if}
		{/if}
	</td>
</tr>
