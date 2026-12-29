{* The "Source:" line for a record: $source from lanlistSourceAttribution(). *}
<p class = "sourceAttribution"><small><strong>Source: </strong>
{if $source.url}<a href = "{$source.url}" rel = "nofollow noopener" target = "_blank">{$source.label}</a>{else}{$source.label}{/if}
{if $source.via != ''} (via {$source.via}){/if}
{if $source.termsUrl} &middot; <a href = "{$source.termsUrl}" rel = "nofollow noopener" target = "_blank">terms and credit</a>{/if}
</small></p>
