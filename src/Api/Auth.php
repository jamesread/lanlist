<?php

declare(strict_types=1);

namespace Lanlist\Api;

use libAllure\Session;
use libAllure\User;

/** Login and permission checks for API actions; they throw instead of rendering, so every caller can render them its own way. */
final class Auth
{
    public static function requireLogin(): User
    {
        if (!Session::isLoggedIn()) {
            throw ApiException::notLoggedIn();
        }

        return Session::getUser();
    }

    public static function requirePriv(string $priv): User
    {
        $user = self::requireLogin();

        if (!$user->hasPriv($priv)) {
            throw ApiException::forbidden('You dont have the ' . $priv . ' permission.');
        }

        return $user;
    }
}
