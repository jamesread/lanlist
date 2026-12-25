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

/** True when this request is a POST carrying this session's CSRF token. */
function lanlistIsCsrfPost(): bool
{
    return strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST' && Csrf::valid(Csrf::sent());
}

/** For pages with a one-off action (approve, dismiss...): stop unless it came from our own POST form. */
function lanlistRequireCsrfPost(): void
{
    if (!lanlistIsCsrfPost()) {
        throw new \libAllure\exceptions\SimpleFatalError('That action needs the button on the page: please go back, reload the page and try again.');
    }
}

/**
 * Form::validate() plus the CSRF token that form.tpl puts in every form. A submission without a
 * valid token (another site posting it, or a session that expired) is shown again with a note,
 * values kept, and never processed.
 */
function lanlistValidateForm(\libAllure\Form $form): bool
{
    if (!$form->isSubmitted()) {
        return false;
    }

    $valid = $form->validate();

    if (!Csrf::valid(Csrf::sent())) {
        global $tpl;
        if (isset($tpl)) {
            $tpl->assign('formError', 'This form had expired, so nothing was saved. Please check it and submit it again.');
        }

        return false;
    }

    return $valid;
}

/** Whether the browser reached us over HTTPS (directly, or through Cloudflare/nginx). */
function lanlistRequestIsHttps(?array $server = null): bool
{
    $server ??= $_SERVER;

    if (!empty($server['HTTPS']) && strtolower((string) $server['HTTPS']) !== 'off') {
        return true;
    }

    if (strtolower((string) ($server['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https') {
        return true;
    }

    return str_contains((string) ($server['HTTP_CF_VISITOR'] ?? ''), '"https"');
}
