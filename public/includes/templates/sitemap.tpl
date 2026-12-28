<h1 class = "pageTitle">Sitemap</h1>

<p>Whether you are a human or a robot, here is a sitemap for you to read.</p>

<p>Machine-readable index: <a href = "sitemap.xml.php">XML sitemap</a> (also listed in <code>robots.txt</code>).</p>

<h3>Lists</h3>
<dl>
	<dt><a href = "{url to=events}">Events</a></dt>
	<dd>The main part of the site, a list of LAN Parties</dd>

	<dt><a href = "{url to=events mode=country}">Events by country</a></dt>
	<dd>Upcoming LAN parties filtered by country.</dd>
	{if $eventsListCountries|@count > 0}
	<dd>
		<ul>
		{foreach from = $eventsListCountries item = "country"}
			<li><a href = "{url to=events mode=country country=$country}">{$country}</a></li>
		{/foreach}
		</ul>
	</dd>
	{/if}

	<dt><a href = "{url to=organizers}">Organizers</a></dt>
	<dd>A list of organizers of LAN Parties.</dd>

	<dt><a href = "{url to=venues}">Venues</a></dt>
	<dd>Venues are physical places where organizers hold their events.</dd>
</dl>

<h3>Users &amp; Accounts</h3>

<dl>
	<dt><a href = "{url to=register}">Register</a></dt>
	<dd>Register a new user account.</dd>

	<dt><a href = "{url to=login}">Login</a></dt>
	<dd>Login with an existing user account.</dd>

	<dt><a href = "account.php">Account (Control Panel)</a></dt>
	<dd>Manage your organization, create events, etc</dd>

	<dt><a href = "{url to=lpps}">Lan Party Publishing Standard (LPPS)</a></dt>
	<dd>Optional JSON feed for organizers who want automated sync; events can always be added manually.</dd>
</dl>
