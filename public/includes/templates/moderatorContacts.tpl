<h2>Organizer contacts</h2>
<p>Contact details for organizers, found by crawlers or added by moderators. They are never shown publicly. Approve an email address only if it is plainly the organizer's (a group or event address, or one the organizer publishes for contact): approved addresses of listed organizers with no members get one "claim your listing" invitation{if !$invitesEnabled} (switched off at the moment){/if}. <strong>Reject and block</strong> a personal address that should not be emailed.</p>

<p>
{foreach from = ['pending', 'approved', 'rejected'] item = "s"}
	{if $s eq $status}<strong>{$s|capitalize}</strong>{else}<a href = "{url to="moderation.contacts" status=$s}">{$s|capitalize}</a>{/if}{if $s neq 'rejected'} &middot; {/if}
{/foreach}
</p>

{if $contacts|@count eq 0}
	<p>No {$status} contacts.</p>
{else}
	<table>
		<thead><tr><th>Organizer</th><th>Contact</th><th>Found on</th><th>Added</th><th>Status</th></tr></thead>
		<tbody>
		{foreach from = $contacts item = "contact"}
			{include file='organizerContactRow.tpl' contactReturn='' contactCanReview=true}
		{/foreach}
		</tbody>
	</table>
{/if}
