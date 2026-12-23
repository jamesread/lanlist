{*
 * An organizer's heading: favicon and title, then its banner. Shared by the organizer page and the random
 * moderation queue. Params: titlePrefix (e.g. "Organizer: "), linkTitle (link the title to the organizer page).
 * Needs logoUrl and faviconUrl (lanlistAddOrganizerImageUrls()).
 *}
<h2>{$titlePrefix|default:''}<img class = "imageIcon favicon" src = "{$organizer.faviconUrl|escape:'html'}" width = "16" height = "16" alt = "" decoding = "async" />

{if !empty($linkTitle)}<a href = "{url to=organizer id=$organizer.id title=$organizer.title}">{$organizer.title}</a>{else}{$organizer.title}{/if}</h2>
{if !empty($organizer.logoUrl)}
<img class = "banner bannerFit" data-quick-banner-mirror alt = "Organizer logo" title = "Organizer logo for {$organizer.title}" src = "{$organizer.logoUrl}" /><br />
{/if}
