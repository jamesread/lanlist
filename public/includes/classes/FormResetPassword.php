<?php

use libAllure\Form;
use libAllure\Session;
use libAllure\ElementPassword;
use libAllure\ElementInput;
use libAllure\DatabaseFactory;

class FormResetPassword extends Form
{
    public function __construct()
    {
        parent::__construct('formResetPassword', 'Reset password');

        if (Session::isLoggedIn()) {
            throw new Exception('It makes no sense to reset your password while logged in.');
        }

        $this->addElement(new ElementInput('resetCode', 'Reset code from your email'));
        $this->getElement('resetCode')->setMinMaxLengths(LANLIST_PASSWORD_RESET_CODE_LENGTH, LANLIST_PASSWORD_RESET_CODE_LENGTH);
        $this->getElement('resetCode')->setRequired(true);
        // The link in the email fills the code in.
        if (isset($_GET['formResetPassword-resetCode']) && is_string($_GET['formResetPassword-resetCode'])) {
            $this->getElement('resetCode')->setValue(trim($_GET['formResetPassword-resetCode']));
        }

        $this->addElement(new ElementPassword('password1', 'New password'));
        $this->addElement(new ElementPassword('password2', 'Password (confirm)'));

        $this->addDefaultButtons('Change Password');
    }

    protected function validateExtended()
    {
        $this->validatePassword();
    }

    /** The user the code belongs to, once validated. */
    private ?int $userId = null;

    private function validatePassword()
    {
        $this->userId = lanlistUserIdByPasswordResetCode(trim((string) $this->getElementValue('resetCode')));

        if ($this->userId === null) {
            $this->getElement('resetCode')->setValidationError('This code is wrong or has expired. Please request a new one.');
        }

        if (strlen($this->getElementValue('password1')) < 6) {
            $this->setElementError('password1', 'Please enter a password that is at least 6 characters long.');
        }

        if ($this->getElementValue('password1') != $this->getElementValue('password2')) {
            $this->setElementError('password2', 'The passwords do not match.');
        }
    }

    public function process()
    {
        if ($this->userId === null || !lanlistUsePasswordResetCode($this->userId, \libAllure\AuthBackend::getBackend()->hashPassword($this->getElementValue('password1')))) {
            throw new libAllure\exceptions\SimpleFatalError('Your password was not changed: the code may have expired. Please request a new one.');
        }

        redirect(url('login'), 'Your password has been changed. You can log in now.');
    }
}
