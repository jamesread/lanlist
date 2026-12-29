<!DOCTYPE html>

<html lang = "en">

<head>
    <meta charset = "utf-8" />
<?php if (\Lanlist\Routing\Urls::needsBaseHref((string) ($_SERVER['REQUEST_URI'] ?? '/'))) { ?>
    <base href = "/" />
<?php } ?>
<?php $minimalTitle = (!defined('REDIRECT') && defined('TITLE')) ? (string) TITLE : 'Redirecting'; ?>
<title><?php echo htmlspecialchars($minimalTitle, ENT_QUOTES, 'UTF-8'); ?> &bull; <?php echo SITE_TITLE; ?></title>

    <link rel = "stylesheet" type = "text/css" href = "resources/stylesheets/main.css?v=20261228a" />
    <link rel = "shortcut icon" type = "image/png" href = "resources/images/favicon.png" />
    <link rel = "apple-touch-icon" href = "resources/images/apple-touch-icon.png" />
    <meta name = "theme-color" content = "#488448" />
    <meta name = "viewport" content = "width=device-width, initial-scale=1" />
    <!-- Log in, register, two-factor, email confirmation and redirect pages: nothing for search engines. -->
    <meta name = "robots" content = "noindex, nofollow" />

    <?php

    if (defined('REDIRECT')) {
        echo '<meta http-equiv = "refresh" content = "3; url=' . htmlspecialchars(REDIRECT, ENT_QUOTES, 'UTF-8') . '"/>';
    }
    ?>
</head>

<body>
    <main class = "minimal">
        
    <div class = "infobox">

    <h1><a href = "/"><?php echo SITE_TITLE_DOMAIN; ?><span class = "tld"><?php echo SITE_TITLE_TLD; ?></span></a></h1>
