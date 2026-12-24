<html>

<body>

<p>Hey {$username|escape:'html'},</p>

<p>Thanks for registering on <a href="{$siteBaseUrl}/">{$siteTitle|escape:'html'}</a>. Please confirm your email address so you can log in:</p>

<p><a href="{$verifyUrl|escape:'html'}">Confirm my email address</a></p>

<p>This link works for {$verifyHours} hours.</p>

<p>If you didn't register, you can ignore this email: the account will be deleted automatically.</p>

</body>

</html>
