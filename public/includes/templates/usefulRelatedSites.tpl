<h1 class = "pageTitle">Useful related sites</h1>

{if $relatedSiteGroups|@count == 0}
<p><em>No related site links have been added yet.</em></p>
{else}
{foreach from=$relatedSiteGroups item="group"}
<section class="usefulRelatedSites-group">
	<h3>
		{if $group.isGlobal}
		{$group.label}
		{elseif $group.eventsListUrl}
		<a href="{$group.eventsListUrl}" title="LAN Parties in {$group.country}">{if $group.flagHtml != ''}<span class="usefulRelatedSites-groupFlag" aria-hidden="true">{$group.flagHtml nofilter}</span> {/if}{$group.label}</a>
		{else}
		{if $group.flagHtml != ''}<span class="usefulRelatedSites-groupFlag" aria-hidden="true">{$group.flagHtml nofilter}</span> {/if}{$group.label}
		{/if}
	</h3>
	<ul>
	{foreach from=$group.sites item="site"}
		<li>
			<a href="{$site.url}" target="_blank" rel="noopener noreferrer">{$site.title}</a>
			{if $site.description != ''} &mdash; {$site.description}{/if}
		</li>
	{/foreach}
	</ul>
</section>
{/foreach}
{/if}
