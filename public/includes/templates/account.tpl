<h2>Account</h2>

{if empty($usernameDiscord)} 
	<p>
		<img src = "resources/images/discord.png" style = "float: left; padding-right: 1em;" />
		<span style = "color: #7289DA; font-weight: bold;">Your Discord User ID is not in your profile!</span> If you add it, site moderators can quickly and easily message you about any issues with events that you create. We absolutely won't spam you, and your Discord User ID is not public to anybody else. Don't delay, <a rel = "nofollow" href = "formHandler.php?formClazz=FormEditUser">edit your user profile today!</a>
	</p>
	<br />
{/if}

<h3>Control Panel</h3>
<p>What would you like to do?</p>
<ul>
{if isset($organization)}
	<li><a href = "{url to=organizer id=$organization.id title=$organization.title}">My organization - {$organization.title}</a>
		{if $organization.published eq 0} 
		<em>- not yet published by admin</em>
		{/if}
		<br />&nbsp;&nbsp;&nbsp;&nbsp;Go to your organizer page, to see all the events, venues and staff that are currently active.
	</li>
	<li><a rel = "nofollow" href = "formHandler.php?formClazz=FormNewEvent">Add a new event</a> <em> - won't be public until organizer is published</em></li>
	<li><a rel = "nofollow" href = "formHandler.php?formClazz=FormNewVenue">Add a new venue</a></li>
	<li><a href = "{url to=lpps}">Lan Party Publishing Standard (LPPS)</a> <em>— optional JSON feed to sync events from your site; manual entry always works</em></li>
	<li><a href = "exportLanpartydb.php">Export to OrgaTalk LAN Party Database</a> <em>— generate TOML for a GitHub PR to archive your past public LANs</em></li>
{else}
	<li><a rel = "nofollow" href = "formHandler.php?formClazz=FormJoinOrganizer">Join onto an existing organizer</strong></a> <em>- if your organization is already registered the site, you can just join up with them.</em></li>
	<li><a rel = "nofollow" href = "formHandler.php?formClazz=FormNewOrganizer">Register as a new organizer</strong></a> <em>- register a new organizer if you cannot find your organizer in the <a href = "{url to=organizers}">organizers list</a>.</em></li>
	<li><a rel = "nofollow" href = "formHandler.php?formClazz=FormNewEvent">Add a new event</a></li>
	<li><a href = "{url to=lpps}">Lan Party Publishing Standard (LPPS)</a> <em>— optional; most organizers add events manually</em></li>
{/if}

	<li><a rel = "nofollow" href = "formHandler.php?formClazz=FormChangePassword">Change password</a></li>
	<li><a href = "{url to=twoFactor}">Two-factor login</a> <em>- {if $twoFactorOn}on{else}off: turn it on to protect your account even if someone learns your password{/if}</em></li>
	<li><a rel = "nofollow" href = "formHandler.php?formClazz=FormEditUser">Edit My Profile</a></li>
	<li><a href = "logout.php">Logout</a></li>

</ul>

<h3>Your data</h3>
<p>See our <a href = "{url to=privacy}">privacy policy</a> for what we keep and why.</p>
<ul>
	<li>{$exportButton nofilter} <em>- a file with everything we hold about your account</em></li>
	<li><a href = "deleteAccount.php">Delete my account</a></li>
</ul>

<h3>Need help?</h3>
{include file = 'discordHelpTechnowax.tpl'}

<h3>Localization</h3>
<p>
This site tries to localize content for you. Based on your GeoIP, the site things you are in <strong>{{$geoip}}</strong>
</p>

