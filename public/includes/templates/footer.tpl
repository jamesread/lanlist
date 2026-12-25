	</aside>

	<footer>
		<p>
			<a href = "linkus.php">Link to us!</a>,
			<a href = "contact.php">Contact</a>,
			<a href = "privacy.php">Privacy</a>,
			<a href = "cookies.php">Cookies</a>,
			<a href = "usefulRelatedSites.php">Useful related sites</a>,
			<a href = "lpps.php">LPPS</a>,
			<a href = "sitemap.php">Sitemap</a>
		</p>
		<p>lanlist &copy; <a href = "licensing.php">The Lan Party Community</a></p>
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

