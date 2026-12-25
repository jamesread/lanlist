<?php

use libAllure\Form;
use libAllure\Session;
use libAllure\ElementPassword;
use libAllure\ElementEmail;
use libAllure\DatabaseFactory;
use Lanlist\Auth\LoginLimiter;

class FormRequestPasswordReset extends Form
{
    private ?array $user = null;

    public function __construct()
    {
        parent::__construct('formRequestPasswordReset', 'Request password reset');

        if (Session::isLoggedIn()) {
            throw new Exception('It makes no sense to request a password reset if you are already logged in.');
        }

        $this->addElement(new ElementEmail('email', 'Your email address'));
        $this->addDefaultButtons('Send me a reset code');
    }

    protected function validateExtended()
    {
        // Login limits: a few requests an hour per IP and per address, whether or not it has an account.
        $limiter = lanlistLoginLimiter();
        if ($limiter->resetStatus(lanlistClientIp(), trim((string) $this->getElementValue('email'))) === LoginLimiter::BLOCKED) {
            $this->setElementError('email', LANLIST_RESET_BLOCKED_MESSAGE);

            return;
        }

        $this->user = $this->findUser();
    }

    private function findUser(): ?array
    {
        $sql = 'SELECT * FROM users u WHERE u.email = :email LIMIT 1';
        $stmt = DatabaseFactory::getInstance()->prepare($sql);
        $stmt->execute([
            'email' => trim((string) $this->getElementValue('email')),
        ]);

        $row = $stmt->fetchRow();

        return is_array($row) ? $row : null;
    }

    public function process()
    {
        $email = trim((string) $this->getElementValue('email'));
        lanlistLoginLimiter()->record(LoginLimiter::KIND_RESET, lanlistClientIp(), $email, $this->user !== null);

        // The same answer whether or not the address has an account, so this form doesn't tell
        // which addresses are registered.
        if ($this->user === null) {
            redirect('formHandler.php?formClazz=FormResetPassword', LANLIST_RESET_SENT_MESSAGE);
        }

        // A random code; only its hash is stored, and it works once, for an hour (password_reset.php).
        $resetCode = lanlistNewPasswordResetCode();

        $sql = 'UPDATE users u SET u.resetCode = :resetCode, u.resetCodeExpiry = NOW() + INTERVAL ' . LANLIST_PASSWORD_RESET_MINUTES . ' MINUTE WHERE u.id = :id LIMIT 1';
        $stmt = DatabaseFactory::getInstance()->prepare($sql);
        $stmt->execute([
            'id' => (int) $this->user['id'],
            'resetCode' => lanlistHashPasswordResetCode($resetCode),
        ]);

        $resetUrl = SITE_BASE_URL . '/formHandler.php?formClazz=FormResetPassword&formResetPassword-resetCode=' . rawurlencode($resetCode);
        $body = '<p>Someone (hopefully you) asked to reset the password for <strong>' . htmlspecialchars((string) $this->user['username'], ENT_QUOTES, 'UTF-8') . '</strong>.</p>'
            . '<p><a href="' . htmlspecialchars($resetUrl, ENT_QUOTES, 'UTF-8') . '">Choose a new password</a></p>'
            . '<p>Or enter this code on the reset page: <code>' . $resetCode . '</code></p>'
            . '<p>The link works once, for ' . LANLIST_PASSWORD_RESET_MINUTES . ' minutes. If you did not ask for this, you can ignore this email.</p>';

        sendEmail($this->user['email'], $body, 'Password Reset Requested');

        redirect('formHandler.php?formClazz=FormResetPassword', LANLIST_RESET_SENT_MESSAGE);
    }
}
