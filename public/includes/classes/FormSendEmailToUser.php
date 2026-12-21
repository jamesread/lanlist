<?php

use libAllure\Form;
use libAllure\Session;
use libAllure\ElementInput;
use libAllure\ElementHidden;
use libAllure\ElementTextbox;
use libAllure\ElementReadOnly;
use libAllure\Logger;

class FormSendEmailToUser extends Form
{
    private ?\libAllure\User $user = null;

    /** @var array<string, mixed> */
    private array $organizer = [];

    public function __construct()
    {
        parent::__construct('formSendEmailToUser', 'Send email to user');

        Session::requirePriv('EDIT_USER');

        $elUid = $this->addElementReadOnly('User', 0, 'uid');

		$sendTo = $this->addElement(new ElementInput('email', 'Email', ''));

        if (isset($_REQUEST['formSendEmailToUser-email'])) {
            $to = $_REQUEST['formSendEmailToUser-email'];

            $sendTo->setValue($to);
            $this->getElement('email')->setValue($to);
        } else if (isset($_REQUEST['formSendEmailToUser-uid'])) {
            $uid = $_REQUEST['formSendEmailToUser-uid'];
            $uid = intval($uid);
            $this->user = \libAllure\User::getUserById($uid);

            $sql = 'SELECT o.* FROM users u LEFT JOIN organizers o ON u.organization = o.id WHERE u.id = :userId LIMIT 1';
            $stmt = \libAllure\DatabaseFactory::getInstance()->prepare($sql);
            $stmt->bindValue(':userId', $this->user->getId());
            $stmt->execute();

            if ($stmt->numRows()) {
                $this->organizer = $stmt->fetchRow();
            }

            if ($this->organizer === []) {
                $this->organizer = ['title' => '???', 'id' => 0];
            }

            $sendTo->description = htmlspecialchars((string)$this->user->getData('email'), ENT_QUOTES, 'UTF-8')
                . ', User: <a href = "' . url('user', ['id' => (int)$this->user->getId()]) . '">'
                . htmlspecialchars((string)$this->user->getData('username'), ENT_QUOTES, 'UTF-8')
                . '</a> Organizer: <a href = "' . url('organizer', ['id' => (int)$this->organizer['id']]) . '">'
                . htmlspecialchars((string)$this->organizer['title'], ENT_QUOTES, 'UTF-8') . '</a>';
            $sendTo->setValue($this->user->getData('email'));
        }

        if ($this->organizer === []) {
            $this->organizer = ['title' => '???', 'id' => 0];
        }

        $this->addElement(new ElementInput('subject', 'Subject', 'Message from a human!'));

        $this->addElement(new ElementTextbox('body', 'Body', "", 'No footer will be appended. From: mailer@lanlist.org'));
        $s = <<<EOF
document.getElementById('formSendEmailToUser-body').setAttribute('rows', '20');
(function () {
    var s = document.createElement('script');
    s.src = 'resources/javascript/rich-text-toggle.js?v=1';
    s.onload = function () { window.lanlistRichTextToggle('formSendEmailToUser-body'); };
    document.body.appendChild(s);
})();
EOF;
        $this->addScript($s);

        $this->loadTemplate();

        $this->addDefaultButtons('Send email');
    }

    private function loadTemplate()
    {
        $allowedTemplates = ['default', 'eventToggled', 'addYourRecentEvents'];
        $template = 'default';

        if (isset($_REQUEST['template']) && in_array((string)$_REQUEST['template'], $allowedTemplates, true)) {
            $template = (string)$_REQUEST['template'];
        }

        global $tpl;

        $tpl->assign('siteBaseUrl', SITE_BASE_URL);
        $tpl->assign('siteTitle', SITE_TITLE);

        if (!empty($this->user)) {
            $tpl->assign('username', $this->user->getUsername());
            $tpl->assign('organizationUrl', urlAbsolute('organizer', ['id' => $this->user->getData('organization')]));
            $tpl->assign('organizer', $this->organizer);
        }

        $content = $tpl->fetch('email.' . $template . '.tpl');
        $subject = 'Message from a human!';

        preg_match('#^Subject: (.+)#', $content, $matches);

        if (count($matches) == 2) {
            $content = trim(str_replace($matches[0], '', $content));
            $subject = $matches[1];
        }

        $this->getElement('body')->setValue(trim($content));
        $this->getElement('subject')->setValue($subject);
    }

    public function process()
	{

		$content = $this->getElementValue('body');
		
		$footer = '<br /><br /><small>This is NOT an automated email, a human wrote this email and sent it to you directly from ' . htmlspecialchars(SITE_TITLE) . '. We try not to spam our users and hope you found this email useful. If you REALLY hate us and want to stop receiving email from us then login to ' . htmlspecialchars(SITE_BASE_URL) . ' and remove your email address from your user profile. You should be able to reply to this email and talk to a human, or check ' . htmlspecialchars(SITE_BASE_URL) . '/contact.php for our latest contact details. </small>';

		// Insert footer just before the closing body tag if it exists, otherwise append to the end of the email

		if (stripos($content, '</body>') === false) {
			$content .= $footer;
		} else {
			$content = str_replace('</body>', $footer . '</body>', $content);
		}

        $subject = $this->getElementValue('subject');


        sendEmail($this->getElementValue('email'), $content, $subject, false);

        $recipient = $this->getElementValue('email');
        $logContent = 'Staff email sent by ' . Session::getUser()->getUsername()
            . ' to ' . $recipient . ', subject: ' . $subject;
        $logMeta = null;
        if (!empty($this->user)) {
            $logContent .= ' (user ' . $this->user->getUsername() . ' #' . $this->user->getId() . ')';
            $logMeta = ['relatedUser' => (int) $this->user->getId()];
            $orgId = (int) ($this->organizer['id'] ?? 0);
            if ($orgId > 0) {
                $logMeta['relatedOrganizer'] = $orgId;
            }
        }
        Logger::messageAudit($logContent, 'STAFF_EMAIL_SENT', $logMeta);

        redirect('listUsers.php?', 'Email sent.');
    }
}
