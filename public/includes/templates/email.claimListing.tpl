{* "Claim your listing": one invitation to an organizer contact (organizer_contacts.php). It must say where
 * the address was found, why we are writing, and how to stop: the UK/EU rules for emailing an address we
 * did not get from its owner. *}
<html>

<body>

<p>Hello,</p>

<p>
<strong>{$organizerTitle}</strong> is listed on <a href="{$siteBaseUrl}/">{$siteTitle}</a>, a free directory that helps
players find LAN parties near them: <a href="{$organizerUrl}">{$organizerUrl}</a>
</p>

<p>
Nobody from {$organizerTitle} manages the listing yet. If you run it, you can claim it for free: create an account (or
log in) and ask to manage it. Then you can add your events, keep the dates, venue and ticket details right, and add
your logo.
</p>

<p><a href="{$claimUrl}"><strong>Claim the {$organizerTitle} listing</strong></a></p>

<p>
This is the only email we will send to this address about it, unless you claim the listing.
</p>

<p><small>
Why you got this: we found this address
{if !empty($sourceUrl)}on <a href="{$sourceUrl}">{$sourceUrl}</a>{else}through our volunteer moderators, who keep the listings up to date{/if}
as a way to contact {$organizerTitle}. We keep it only to contact {$organizerTitle} about its listing, and we never
show it publicly or share it. Wrong address, or don't want emails from us?
<a href="{$unsubscribeUrl}">Unsubscribe</a> and we will never email it again.
Our <a href="{$privacyUrl}">privacy policy</a> explains your rights, including having the address deleted.
You can also reply to this email.<br />
&mdash; {$siteTitle}
</small></p>

</body>

</html>
