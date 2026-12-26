<?php

require_once __DIR__ . '/FormHelpers.php';

use Lanlist\Api\Csrf;
use libAllure\Form;
use libAllure\ElementHtml;
use libAllure\Logger;

/**
 * The register form. Bot checks (registration_guard.php) run before the normal field checks; the
 * account is created unverified and only gets the welcome email once its email is confirmed
 * (email_verification.php).
 */
/** Letters, digits, space and . _ - @, starting with a letter or digit: nothing that means anything in HTML. */
const LANLIST_USERNAME_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9 ._@-]*$/';

class FormRegister extends Form
{
    /** Set when a check decides this is a bot that should be told nothing (the honeypot). */
    private bool $silentlyDropped = false;

    /** @var callable|null fn(string $host, string $type): bool, for tests */
    public $dnsCheck = null;

    /** @var callable|null see lanlistTurnstileVerify(), for tests */
    public $turnstilePost = null;

    public function __construct()
    {
        parent::__construct('formRegister', 'Create your account');

        $this->addElement(lanlistInputElement('username', 'Username', 'text', 'autocomplete = "username" autocapitalize = "none" spellcheck = "false" maxlength = "32"'));
        $this->addElement(lanlistInputElement('email', 'Email address', 'email', 'autocomplete = "email" maxlength = "128"'));
        $this->getElement('email')->description = "We'll send a link to this address. You'll need to click it before you can log in.";
        $this->addElement(new \LanlistPasswordElement('password1', 'Password', 'new-password'));
        $this->getElement('password1')->description = 'At least 6 characters.';
        $this->addElement(new \LanlistPasswordElement('password2', 'Confirm password', 'new-password'));
        $this->addElement(new ElementHtml('registrationGuard', null, lanlistRegistrationGuardHtml()));

        $this->addDefaultButtons('Create account');

        // Start the time trap whenever the form is shown (register.php, or formHandler.php).
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            lanlistRegistrationMarkFormShown();
        }
    }

    public function validateExtended()
    {
        $ip = lanlistClientIp();
        $username = trim((string) $this->getElementValue('username'));
        $block = $this->botCheckProblem($ip);

        if ($block === 'honeypot') {
            lanlistRegistrationBlocked($block, $ip, $username);
            $this->silentlyDropped = true;

            return;
        }

        if ($block !== null) {
            lanlistRegistrationBlocked($block, $ip, $username);
            $this->setElementError('email', LANLIST_REGISTER_BLOCK_MESSAGES[$block]);

            return;
        }

        $this->validateUsername();
        $this->validatePassword();
        $this->validateEmail();
    }

    /** The first bot check this request fails, or null. Cheap local checks go before Cloudflare. */
    private function botCheckProblem(string $ip): ?string
    {
        if (trim((string) ($_POST[LANLIST_REGISTER_HONEYPOT_FIELD] ?? '')) !== '') {
            return 'honeypot';
        }

        if (!Csrf::valid(Csrf::sent())) {
            return 'csrf';
        }

        $timing = lanlistRegistrationTimingProblem($_SESSION[LANLIST_REGISTER_SESSION_KEY] ?? null, time());
        if ($timing !== null) {
            return $timing;
        }

        $rateLimit = lanlistRegistrationRateLimitProblem($ip);
        if ($rateLimit !== null) {
            return $rateLimit;
        }

        if (lanlistTurnstileEnabled()) {
            $token = (string) ($_POST['cf-turnstile-response'] ?? '');

            return lanlistTurnstileVerify($token, $ip, $this->turnstilePost);
        }

        return null;
    }

    private function validateEmail()
    {
        global $db;

        $email = trim((string) $this->getElementValue('email'));
        $problem = lanlistRegistrationEmailProblem($email, $this->dnsCheck);

        if ($problem !== null) {
            $this->setElementError('email', $problem);

            return;
        }

        $stmt = $db->prepare('SELECT id FROM users WHERE LOWER(TRIM(email)) = LOWER(:email) LIMIT 1');
        $stmt->bindValue(':email', $email);
        $stmt->execute();

        if ($stmt->numRows() > 0) {
            $this->setElementError('email', 'That email address already has an account. You can log in, or request a password reset.');
        }
    }

    private function validateUsername()
    {
        global $db;

        $username = trim((string) $this->getElementValue('username'));

        if (strlen($username) < 4) {
            $this->setElementError('username', 'Username should be more than 4 chars.');

            return;
        }

        if (strlen($username) > 32) {
            $this->setElementError('username', 'Username should be at most 32 chars.');

            return;
        }

        if (!preg_match(LANLIST_USERNAME_PATTERN, $username)) {
            $this->setElementError('username', 'Usernames can use letters, numbers, spaces and . _ - @ only, and must start with a letter or number.');

            return;
        }

        if (str_starts_with(strtolower($username), LANLIST_SERVICE_USERNAME_PREFIX)) {
            $this->setElementError('username', 'Usernames starting with "' . LANLIST_SERVICE_USERNAME_PREFIX . '" are kept for service accounts.');

            return;
        }

        $sql = 'SELECT username FROM users WHERE username = :username';
        $stmt = $db->prepare($sql);
        $stmt->bindValue(':username', $username);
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
        global $db;

        $ip = lanlistClientIp();
        $username = trim((string) $this->getElementValue('username'));

        if ($this->silentlyDropped) {
            // Look like it worked, so the bot learns nothing.
            redirect(url('login'), 'Nearly done! We have emailed you a link to confirm your address. Please click it, then log in.');

            return;
        }

        $email = trim((string) $this->getElementValue('email'));

        $sql = 'INSERT INTO users (username, password, registered, email) VALUES (:username, :password, now(), :email) ';
        $stmt = $db->prepare($sql);
        $stmt->bindValue(':username', $username);
        $stmt->bindValue(':password', \libAllure\AuthBackend::getBackend()->hashPassword($this->getElementValue('password1')));
        $stmt->bindValue(':email', $email);
        $stmt->execute();
        $userId = (int) $db->lastInsertId();

        lanlistRecordRegistrationAttempt($ip, 'registered', $username);
        unset($_SESSION[LANLIST_REGISTER_SESSION_KEY]);
        Logger::messageDebug('New account ' . $username . ' from ' . $ip . ', waiting for email confirmation', 'USER_REGISTERED_UNVERIFIED', ['relatedUser' => $userId]);

        lanlistSendEmailVerification(['id' => $userId, 'username' => $username, 'email' => $email]);

        redirect(
            url('login', ['formLogin-username' => $username]),
            'Nearly done! We have emailed you a link to confirm your address. Please click it, then log in.'
        );
    }
}
