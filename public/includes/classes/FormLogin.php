<?php

require_once __DIR__ . '/FormHelpers.php';

use libAllure\Form;
use libAllure\Session;
use libAllure\ElementInput;
use libAllure\ElementPassword;

class FormLogin extends Form
{
    public function __construct()
    {
        parent::__construct('formLogin', 'Log in to your account');

        $this->addElement(lanlistInputElement('username', 'Username', 'text', 'autocomplete = "username" autocapitalize = "none" spellcheck = "false"'));
        $this->addElement(new \LanlistPasswordElement('password', 'Password', 'current-password'));

        $this->addDefaultButtons('Log in');
    }

    public function process()
    {
    }
}
