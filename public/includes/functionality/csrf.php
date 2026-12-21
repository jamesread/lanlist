<?php

/**
 * CSRF token for forms and scripts that change data (see Lanlist\Api\Csrf).
 * Forms: put {csrf} inside the <form>. Scripts: send the X-CSRF-Token header, read from
 * <meta name="csrf-token"> (header.tpl prints it).
 */

use Lanlist\Api\Csrf;

function lanlistCsrfToken(): string
{
    return Csrf::token();
}

/** Smarty {csrf}: the hidden form field. */
function smartyFunctionCsrf(): string
{
    return '<input type="hidden" name="' . Csrf::FIELD . '" value="' . htmlspecialchars(Csrf::token(), ENT_QUOTES, 'UTF-8') . '" />';
}

/** A one-button POST form for an action link (Delete, Clone...), for pages that echo their HTML. */
function lanlistActionButton(string $action, string $label, string $method = 'POST', string $class = ''): string
{
    $confirm = $class === 'confirm-action' ? ' onsubmit="return window.confirm(\'' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '? This cannot be undone.\')"' : '';
    $html = '<form method="post" action="' . htmlspecialchars($action, ENT_QUOTES, 'UTF-8') . '" class="inline-action-form' . ($class !== '' ? ' ' . $class : '') . '"' . $confirm . '>';
    $html .= smartyFunctionCsrf();
    if ($method !== 'POST') {
        $html .= '<input type="hidden" name="_method" value="' . htmlspecialchars($method, ENT_QUOTES, 'UTF-8') . '" />';
    }

    return $html . '<button type="submit" class="link-button">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</button></form>';
}

/** Smarty {action_button to=api.event.clone id=$e.id label=Clone [method=DELETE] [confirm="..."]}. */
function smartyFunctionActionButton(array $params): string
{
    $name = (string) ($params['to'] ?? '');
    $label = (string) ($params['label'] ?? '');
    $method = strtoupper((string) ($params['method'] ?? 'POST'));
    $extra = [];
    foreach (['published', 'return'] as $field) {
        if (isset($params[$field])) {
            $extra[$field] = (string) $params[$field];
        }
    }
    unset($params['to'], $params['label'], $params['method'], $params['published'], $params['return']);

    $html = lanlistActionButton(url($name, $params), $label, $method);
    $hidden = '';
    foreach ($extra as $field => $value) {
        $hidden .= '<input type="hidden" name="' . $field . '" value="' . htmlspecialchars($value, ENT_QUOTES, 'UTF-8') . '" />';
    }

    return str_replace('<button', $hidden . '<button', $html);
}
