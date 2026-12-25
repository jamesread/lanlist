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
        $this->addElement(new ElementHtml('msg', null, '<p>This deletes the account and its personal data, and emails the user. Their events stay listed, and log entries stay with their name replaced. It can\'t be undone.</p>'));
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

        redirect('listUsers.php', 'The account and its personal data have been deleted.');
    }
}
