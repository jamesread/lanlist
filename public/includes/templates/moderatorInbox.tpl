<h2>Moderator inbox</h2>
<p>Comments moderators have left on events and organizers. Only moderators and admins see them. A comment is read once you open the page it is on, or mark it read here.</p>

<p>
	{if $showAll}<a href = "{url to="moderation.inbox"}">Unread only</a>{else}<a href = "{url to="moderation.inbox" all=1}">Show all comments</a>{/if}
	{if $unreadCount > 0} &middot; {$unreadCount} unread{/if}
</p>

{if $unreadCount > 0}
<form method = "post" action = "{url to="moderation.inbox"}" class = "inline-action-form">{csrf}<input type = "hidden" name = "action" value = "markAllRead" /><button type = "submit">Mark all read</button></form>
{/if}

{if $comments|@count eq 0}
	<p>{if $showAll}No comments yet.{else}Nothing unread.{/if}</p>
{else}
	<ul class = "moderator-comments">
	{foreach from = $comments item = "comment"}
		<li class = "moderator-comment{if not $comment.isRead} unread{/if}">
			<div class = "moderator-comment-meta">
				<strong>{$comment.authorUsername|default:"(deleted account)"}</strong> on
				{$comment.entityType}
				{if $comment.url}<a href = "{$comment.url}">{$comment.entityTitle}</a>{else}#{$comment.entityId} (deleted){/if},
				<time datetime = "{$comment.postedAt}Z">{$comment.postedAt} UTC</time>
				{if not $comment.isRead}
					<form method = "post" action = "{url to="moderation.inbox"}" class = "inline-action-form">{csrf}<input type = "hidden" name = "action" value = "markRead" /><input type = "hidden" name = "id" value = "{$comment.id}" /><button type = "submit" class = "link-button">Mark read</button></form>
				{/if}
			</div>
			<div class = "moderator-comment-body">{$comment.body|escape:"html"|nl2br nofilter}</div>
		</li>
	{/foreach}
	</ul>
	{if $nextBefore}<p><a href = "{if $showAll}{url to="moderation.inbox" all=1 before=$nextBefore}{else}{url to="moderation.inbox" before=$nextBefore}{/if}">Older comments</a></p>{/if}
{/if}
