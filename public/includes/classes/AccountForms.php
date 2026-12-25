<?php

/**
 * The form of deleteAccount.php, which does its processing. In a file not named after a class, so
 * formHandler.php can't load it on its own.
 */

require_once __DIR__ . '/FormHelpers.php';
require_once __DIR__ . '/TwoFactorForms.php';

use libAllure\ElementHtml;
use libAllure\Form;

class FormDeleteAccount extends Form
{
    public function __construct(bool $askForCode)
    {
        parent::__construct('formDeleteAccount', 'Delete my account');

        $this->addElement(new \LanlistPasswordElement('password', 'Your password', 'current-password'));
        if ($askForCode) {
            $this->addElement(lanlistTwoFactorCodeElement('Code from your app, or a recovery code'));
        }
        $this->addElement(lanlistInputElement('confirm', 'Type ' . LANLIST_DELETE_CONFIRM_WORD . ' to confirm', 'text', 'autocomplete = "off" autocapitalize = "characters" spellcheck = "false"'));
        $this->addDefaultButtons('Delete my account for good');
    }

    public function process()
    {
    }
}
