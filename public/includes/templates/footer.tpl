	</aside>

	<footer>
		<p>
			<a href = "{url to=linkUs}">Link to us!</a>,
			<a href = "{url to=contact}">Contact</a>,
			<a href = "{url to=privacy}">Privacy</a>,
			<a href = "{url to=cookies}">Cookies</a>,
			<a href = "{url to=relatedSites}">Useful related sites</a>,
			<a href = "{url to=lpps}">LPPS</a>,
			<a href = "{url to=sitemap}">Sitemap</a>
		</p>
		<p>lanlist &copy; <a href = "{url to=licensing}">The Lan Party Community</a></p>
	</footer>
	<script type="text/javascript" src="resources/javascript/table-sort.js?v=1" defer></script>
{if ($includeInlineEdit|default:false) || ($isModerator|default:false)}
	<script type="text/javascript" src="resources/javascript/inline-edit.js?v=4"></script>
{/if}
{if $includeQuickModeration|default:false}
	<script type="text/javascript" src="resources/javascript/quick-moderation.js?v=2"></script>
{/if}
{if $includeLogListFilters|default:false}
	<script type="text/javascript" src="resources/javascript/list-logs.js?v=1"></script>
{/if}
</body>

</html>

