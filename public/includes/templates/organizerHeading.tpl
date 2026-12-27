{*
 * An organizer's heading: favicon and title, then its banner. Shared by the organizer page and the random
 * moderation queue. Params: titlePrefix (e.g. "Organizer: "), linkTitle (link the title to the organizer page),
 * pageTitle (the organizer page: an h1, the page's one main heading; otherwise an h2).
 * Needs logoUrl and faviconUrl (lanlistAddOrganizerImageUrls()).
 *}
{if !empty($pageTitle)}<h1 class = "pageTitle">{else}<h2>{/if}{$titlePrefix|default:''}<img class = "imageIcon favicon" src = "{$organizer.faviconUrl}" width = "16" height = "16" alt = "" decoding = "async" />

{if !empty($linkTitle)}<a href = "{url to=organizer id=$organizer.id title=$organizer.title}">{$organizer.title}</a>{else}{$organizer.title}{/if}{if !empty($pageTitle)}</h1>{else}</h2>{/if}
{if !empty($organizer.logoUrl)}
<img class = "banner bannerFit" data-quick-banner-mirror alt = "Organizer logo" title = "Organizer logo for {$organizer.title}" src = "{$organizer.logoUrl}" /><br />
{/if}
