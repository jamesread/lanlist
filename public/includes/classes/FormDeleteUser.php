<?php

use libAllure\Form;
use libAllure\ElementHtml;
use libAllure\Session;
use libAllure\Logger;
use libAllure\User;

class FormDeleteUser extends Form
{
    public function __construct()
    {
        parent::__construct('formDeleteUser', 'Delete user?');

        requirePriv('USER_DELETE');

        $uid = (int) ($_REQUEST['formDeleteUser-uid'] ?? 0);
        self::refuseAdminTarget($uid);

        $this->addElementReadOnly('User', (string) $uid, 'uid');
        $this->addElement(new ElementHtml('msg', null, 'Sure?'));
        $this->addDefaultButtons('Delete user');
    }

    /** Only admins can delete an admin. */
    private static function refuseAdminTarget(int $uid): void
    {
        if ($uid > 0 && !Session::hasPriv('SUPERUSER') && lanlistUserIsAdmin($uid)) {
            throw new libAllure\exceptions\SimpleFatalError('Only admins can delete an admin\'s account.');
        }
    }

    public function process()
    {
        global $db;

        $uid = (int) $this->getElementValue('uid');
        self::refuseAdminTarget($uid);
        $target = User::getUserById($uid);
        $targetUsername = $target ? $target->getUsername() : '(unknown)';

        $sql = 'DELETE FROM users WHERE id = :id LIMIT 1';
        $stmt = $db->prepare($sql);
        $stmt->bindValue(':id', $uid);
        $stmt->execute();

        Logger::messageAudit(
            'User ' . $targetUsername . ' (' . $uid . ') deleted by ' . Session::getUser()->getUsername(),
            'DELETE_USER',
            ['relatedUser' => $uid]
        );

        redirect('listUsers.php', 'Dead and gone.');
    }
}
