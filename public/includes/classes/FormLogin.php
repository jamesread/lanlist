<?php

require_once __DIR__ . '/FormHelpers.php';

use libAllure\Form;
use libAllure\Session;
use libAllure\ElementInput;
use libAllure\ElementPassword;
use libAllure\ElementHtml;

class FormLogin extends Form
{
    public function __construct()
    {
        parent::__construct('formLogin', 'Log in to your account');

        $this->addElement(lanlistInputElement('username', 'Username', 'text', 'autocomplete = "username" autocapitalize = "none" spellcheck = "false"'));
        $this->addElement(new \LanlistPasswordElement('password', 'Password', 'current-password'));

        // Empty unless addTurnstile() fills it; placed here so it renders above the button.
        $this->addElement(new ElementHtml('loginGuard', null, ''));

        $this->addDefaultButtons('Log in');
    }

    /** Shows the Turnstile widget (login limits: too many recent failures). */
    public function addTurnstile(): void
    {
        $this->getElement('loginGuard')->setValue(lanlistTurnstileWidgetHtml(LANLIST_LOGIN_TURNSTILE_ACTION));
    }

    public function process()
    {
    }
}
