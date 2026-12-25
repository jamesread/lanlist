<?php

/**
 * The forms of twoFactor.php, which does their processing. They live in one file not named after a
 * class, so formHandler.php can't load them on their own.
 */

require_once __DIR__ . '/FormHelpers.php';

use libAllure\ElementHtml;
use libAllure\Form;

function lanlistTwoFactorCodeElement(string $caption = 'Code from your app'): \libAllure\ElementInput
{
    return lanlistInputElement('code', $caption, 'text', 'autocomplete = "one-time-code" autocapitalize = "none" spellcheck = "false" maxlength = "16"');
}

/** During login: the code from the app, or a recovery code. */
class FormTwoFactorCode extends Form
{
    public function __construct()
    {
        parent::__construct('formTwoFactorCode', 'Two-factor login');

        $this->addElement(lanlistTwoFactorCodeElement('Code from your authenticator app, or a recovery code'));
        $this->addDefaultButtons('Continue');
    }

    public function process()
    {
    }
}

/** Turning it on: scan the QR code, then prove it with one code. */
class FormTwoFactorSetup extends Form
{
    public function __construct(string $qrSvg, string $secretForDisplay)
    {
        parent::__construct('formTwoFactorSetup', 'Set up two-factor login');

        $this->addElement(new ElementHtml('instructions', null,
            '<ol class = "two-factor-steps">'
            . '<li>Open an authenticator app on your phone (for example Aegis, 2FAS, Google Authenticator, Microsoft Authenticator, or a password manager).</li>'
            . '<li>Scan this QR code with it:<div class = "two-factor-qr">' . $qrSvg . '</div>'
            . 'Or type in this key: <code class = "two-factor-secret">' . htmlspecialchars($secretForDisplay, ENT_QUOTES, 'UTF-8') . '</code>'
            . ' <button type = "button" class = "copy-button" data-copy = "' . htmlspecialchars(str_replace(' ', '', $secretForDisplay), ENT_QUOTES, 'UTF-8') . '">Copy key</button></li>'
            . '<li>Enter the 6-digit code the app shows.</li>'
            . '</ol>'
            . '<script src = "/resources/javascript/copy-button.js?v=1" defer></script>'));
        $this->addElement(lanlistTwoFactorCodeElement('6-digit code'));
        $this->addDefaultButtons('Turn on two-factor login');
    }

    public function process()
    {
    }
}

class FormTwoFactorRecoveryCodes extends Form
{
    public function __construct()
    {
        parent::__construct('formTwoFactorRecoveryCodes', 'New recovery codes');

        $this->addElement(new ElementHtml('about', null, '<p>Makes 10 new recovery codes. The old ones stop working.</p>'));
        $this->addElement(lanlistTwoFactorCodeElement());
        $this->addDefaultButtons('Make new recovery codes');
    }

    public function process()
    {
    }
}

class FormTwoFactorDisable extends Form
{
    public function __construct()
    {
        parent::__construct('formTwoFactorDisable', 'Turn off two-factor login');

        $this->addElement(new \LanlistPasswordElement('password', 'Your password', 'current-password'));
        $this->addElement(lanlistTwoFactorCodeElement('Code from your app, or a recovery code'));
        $this->addDefaultButtons('Turn off two-factor login');
    }

    public function process()
    {
    }
}
