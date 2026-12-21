<?php

require_once 'includes/common.php';

use libAllure\Session;

if (!Session::isLoggedIn()) {
    redirect(url('home'), 'You are already logged out!');
} else {
    Session::logout();
    redirect(url('home'), 'Logged out.');
}
