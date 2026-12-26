<?php

use libAllure\Form;
use libAllure\ElementHtml;
use libAllure\Session;

class FormDeleteUser extends Form
{
    public function __construct()
    {
        parent::__construct('formDeleteUser', 'Delete user?');

        requirePriv('USER_DELETE');

        $uid = (int) ($_REQUEST['formDeleteUser-uid'] ?? 0);
        self::refuseAdminTarget($uid);

        $this->addElementReadOnly('User', (string) $uid, 'uid');
        $this->addElement(new ElementHtml('msg', null, '<p>This clears the account\'s personal data (username, email, password, profile), renames it "deleted user #ID" so it can\'t be logged in to, and emails the user. Their events, reviews and log entries stay, linked to the renamed account. It can\'t be undone.</p>'));
        $this->addDefaultButtons('Delete user');
    }

    /** Not your own account here; and only admins can delete an admin (lanlistDeleteAccount() then refuses admins outright). */
    private static function refuseAdminTarget(int $uid): void
    {
        if ($uid > 0 && $uid === (int) Session::getUser()->getId()) {
            throw new libAllure\exceptions\SimpleFatalError('To delete your own account, use "Delete my account" on your account page.');
        }

        if ($uid > 0 && !Session::hasPriv('SUPERUSER') && lanlistUserIsAdmin($uid)) {
            throw new libAllure\exceptions\SimpleFatalError('Only admins can delete an admin\'s account.');
        }
    }

    public function process()
    {
        $uid = (int) $this->getElementValue('uid');
        self::refuseAdminTarget($uid);
        // The same deletion as "Delete my account": personal data goes, events and logs stay without it.
        lanlistDeleteAccount($uid, Session::getUser()->getUsername());

        redirect('listUsers.php', 'The account has been anonymised and its personal data deleted.');
    }
}
