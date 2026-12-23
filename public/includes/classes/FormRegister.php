<?php

use libAllure\Form;
use libAllure\Session;
use libAllure\ElementInput;
use libAllure\ElementPassword;
use libAllure\Logger;

class FormRegister extends Form
{
    public function __construct()
    {
        parent::__construct('formRegister', 'Register a new account');

        $this->addElement(new ElementInput('username', 'Username'));
        $this->addElement(new ElementPassword('password1', 'Password'));
        $this->addElement(new ElementPassword('password2', 'Password (confirm)'));
        $this->addElement(new ElementInput('email', 'E-Mail address'));

        $this->addDefaultButtons('Register');
    }

    public function validateExtended()
    {
        $this->validateUsername();
        $this->validatePassword();
        $this->validateEmail();
    }

    private function validateEmail()
    {
        // Fixme.
    }

    private function validateUsername()
    {
        global $db;

        if (strlen($this->getElementValue('username')) < 4) {
            $this->setElementError('username', 'Username should be more than 4 chars.');
        }

        $sql = 'SELECT username FROM users WHERE username = :username';
        $stmt = $db->prepare($sql);
        $stmt->bindValue(':username', $this->getElementValue('username'));
        $stmt->execute();

        if ($stmt->numRows() > 0) {
            $this->setElementError('username', 'That username has already been taken.');
        }
    }

    private function validatePassword()
    {
        if (strlen($this->getElementValue('password1')) < 6) {
            $this->setElementError('password1', 'Please provide a password which is at least 6 characters long before you get h4xed.');
        }

        if ($this->getElementValue('password1') != $this->getElementValue('password2')) {
            $this->setElementError('password2', 'Passwords do not match.');
        }
    }

    public function process()
    {
        global $db, $tpl;

        $username = $this->getElementValue('username');
        $email = trim((string) $this->getElementValue('email'));

        $sql = 'INSERT INTO users (username, password, registered, email) VALUES (:username, :password, now(), :email) ';
        $stmt = $db->prepare($sql);
        $stmt->bindValue(':username', $username);
        $stmt->bindValue(':password', sha1($this->getElementValue('password1')));
        $stmt->bindValue(':email', $email);
        $stmt->execute();

        Logger::messageNormal('New user registration: ' . $username, 'USER_REGISTERED');
        sendEmailToAdmins('Username: ' . $username, 'New user registration: ' . $username);

        $tpl->assign('siteBaseUrl', SITE_BASE_URL);
        $tpl->assign('siteTitle', SITE_TITLE);
        $tpl->assign('username', $username);
        $tpl->assign(
            'loginUrl',
            urlAbsolute('login', ['formLogin-username' => $username])
        );
        sendEmail($email, $tpl->fetch('email.welcome.tpl'), 'Welcome!');

        redirect(url('login', ['formLogin-username' => $username]), 'Registeration complete!');
    }
}
