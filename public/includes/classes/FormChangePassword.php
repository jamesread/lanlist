<?php

use libAllure\Form;
use libAllure\Session;
use libAllure\ElementPassword;
use libAllure\AuthBackend;
use libAllure\exceptions\IncorrectPasswordException;
use libAllure\exceptions\UserNotFoundException;

class FormChangePassword extends Form
{
    public function __construct()
    {
        parent::__construct('formChangePassword', 'Change password');

        if (!Session::isLoggedIn()) {
            throw new Exception('You need to be logged in to change your password.');
        }

        // The current password too: a stolen session (or a borrowed laptop) cannot lock the owner out.
        $this->addElement(new ElementPassword('currentPassword', 'Current password'));
        $this->addElement(new ElementPassword('password1', 'New password'));
        $this->addElement(new ElementPassword('password2', 'Password (confirm)'));

        $this->addDefaultButtons('Change Password');
    }

    protected function validateExtended()
    {
        $this->validateCurrentPassword();
        $this->validatePassword();
    }

    private function validateCurrentPassword()
    {
        try {
            AuthBackend::getBackend()->checkCredentials(Session::getUser()->getUsername(), (string) $this->getElementValue('currentPassword'));
        } catch (IncorrectPasswordException | UserNotFoundException $e) {
            $this->setElementError('currentPassword', 'That is not your current password.');
        }
    }

    private function validatePassword()
    {
        if (strlen($this->getElementValue('password1')) < 6) {
            $this->setElementError('password1', 'Please enter a password that is at least 6 characters long.');
        }

        if ($this->getElementValue('password1') != $this->getElementValue('password2')) {
            $this->setElementError('password2', 'The passwords do not match.');
        }
    }

    public function process()
    {
        Session::getUser()->setData('password', AuthBackend::getBackend()->hashPassword($this->getElementValue('password1')));
        \libAllure\Logger::messageAudit('Password changed by ' . Session::getUser()->getUsername() . '.', 'PASSWORD_CHANGED', ['relatedUser' => (int) Session::getUser()->getId()]);

        redirect('account.php', 'Your password has been changed.');
    }
}
