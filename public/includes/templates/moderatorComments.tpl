{* Moderator comments on an event or organizer (moderator_comments.php). Moderators and admins only.
 * Params: moderatorComments, moderatorCommentsType, moderatorCommentsId. *}
<div class = "paralellContainer" id = "moderator-comments">
	<h3>Moderator comments ({$moderatorComments|@count})</h3>
	<p class = "subtle">Only moderators and admins see these.</p>
	{if $moderatorComments|@count gt 0}
	<ul class = "moderator-comments">
	{foreach from = $moderatorComments item = "comment"}
		<li class = "moderator-comment{if not $comment.isRead} unread{/if}">
			<div class = "moderator-comment-meta"><strong>{$comment.authorUsername|default:"(deleted account)"}</strong>, <time datetime = "{$comment.postedAt}Z">{$comment.postedAt} UTC</time>{if not $comment.isRead} <span class = "moderator-comment-new">new</span>{/if}</div>
			<div class = "moderator-comment-body">{$comment.body|escape:"html"|nl2br nofilter}</div>
		</li>
	{/foreach}
	</ul>
	{/if}
	<form method = "post" action = "{url to="moderation.inbox"}" class = "moderator-comment-form">
		{csrf}
		<input type = "hidden" name = "action" value = "comment" />
		<input type = "hidden" name = "entityType" value = "{$moderatorCommentsType}" />
		<input type = "hidden" name = "entityId" value = "{$moderatorCommentsId}" />
		<label for = "moderator-comment-body">Add a comment</label>
		<textarea id = "moderator-comment-body" name = "body" rows = "3" maxlength = "4000" required></textarea>
		<button type = "submit">Post comment</button>
	</form>
</div>
