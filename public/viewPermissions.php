<?php

require_once 'includes/widgets/header.php';

use libAllure\Session;

if (Session::isLoggedIn()) {
    echo '<table>';
    echo '<tr><th>Priv</th><th>Source</th><th>Source Title</th></tr>';

    foreach (Session::getUser()->getPrivs() as $priv) {
        echo '<tr>';
        echo '<td>' . htmlspecialchars((string) $priv['key'], ENT_QUOTES, 'UTF-8') . '</td>';
        echo '<td>' . htmlspecialchars((string) $priv['source'], ENT_QUOTES, 'UTF-8') . '</td>';
        echo '<td>' . htmlspecialchars((string) $priv['sourceTitle'], ENT_QUOTES, 'UTF-8') . '</td>';
        echo '</tr>';
    }

    echo '</table>';
}

require_once 'includes/widgets/footer.php';
