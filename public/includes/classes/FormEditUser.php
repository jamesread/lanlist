<?php

require_once __DIR__ . '/FormHelpers.php';

use libAllure\Form;
use libAllure\Session;
use libAllure\ElementInput;
use libAllure\ElementHidden;
use libAllure\ElementSelect;
use libAllure\ElementHtml;
use libAllure\ElementPassword;
use libAllure\DatabaseFactory;
use libAllure\Logger;

class FormEditUser extends Form
{
    private $showModeratorNewsletterFrequency = false;
    private $showOrganizerEmailPreferences = false;

    /** The id of the user being edited, fixed when the form is built (never the posted uid). */
    private int $targetId = 0;

    /** Admin fields (group, organizer, password) are shown: EDIT_USER, editing someone else... */
    private bool $canEditAdminFields = false;

    /** ...and the group can be changed: never your own. */
    private bool $canChangeGroup = false;

    public function __construct()
    {
        parent::__construct('formEditUser', 'Edit User');

        if (!Session::isLoggedIn()) {
            redirect(url('login'), 'You need to login before editing a user profile.');
        }

        $user = $this->getUser();

        if (!$user) {
            throw new libAllure\exceptions\SimpleFatalError('That user does not exist.');
        }

        $this->targetId = (int) $user['id'];
        $editingSelf = $this->targetId === (int) Session::getUser()->getId();

        // Only admins may edit an admin's account (their email decides who can reset its password).
        if (!$editingSelf && !Session::hasPriv('SUPERUSER') && lanlistUserIsAdmin($this->targetId)) {
            throw new libAllure\exceptions\SimpleFatalError('Only admins can edit an admin\'s account.');
        }

        $this->canEditAdminFields = Session::hasPriv('EDIT_USER');
        $this->canChangeGroup = $this->canEditAdminFields && !$editingSelf;

        $this->addElementReadOnly('Username', $user['username']);
        $this->addElement(new ElementHidden('uid', null, $user['id']));

        $this->addElement(new ElementInput('email', 'Email Address', $user['email']));
        $this->getElement('email')->setMinMaxLengths(0, 64);

        $steam = $this->addElement(new ElementInput('usernameSteam', 'Steam Username', $user['usernameSteam'], 'Plaese do include your Steam username - its a good way for us to get in contact.'));
        $steam->setMinMaxLengths(0, 64);
        $steam->description = 'Message each other like it is 1999!';

        $discord = $this->addElement(new ElementInput('discordUser', 'Discord User ID', $user['discordUser']));
        $discord->setMinMaxLengths(0, 128);
        $discord->description = 'Open Discord, click your profile icon in the bottom-left, and click "Copy User ID". This field is visible by admins, so they can message you.';

        if ((int) $user['group'] === MODERATOR_GID) {
            $this->showModeratorNewsletterFrequency = true;

            $newsletterFrequency = new ElementSelect(
                'moderatorNewsletterFrequency',
                'Moderator newsletter',
                $user['moderatorNewsletterFrequency'] ?? 'daily'
            );
            foreach (lanlistModeratorNewsletterFrequencyOptions() as $value => $label) {
                $newsletterFrequency->addOption($label, $value);
            }
            $newsletterFrequency->description = 'How often you receive the automated moderator site-checks email.';
            $this->addElement($newsletterFrequency);
        }

        if ((int) ($user['organization'] ?? 0) > 0) {
            $this->showOrganizerEmailPreferences = true;

            $this->addElement(new ElementHtml(null, null, 'Email notifications'));

            $organizerUpdates = new ElementSelect(
                'organizerUpdateEmails',
                'Organizer update emails',
                $user['organizerUpdateEmails'] ?? 'always'
            );
            foreach (lanlistOrganizerUpdateEmailOptions() as $value => $label) {
                $organizerUpdates->addOption($label, $value);
            }
            $organizerUpdates->description = 'When someone edits your organizer profile, or for occasional post-event reminders.';
            $this->addElement($organizerUpdates);

            $eventUpdates = new ElementSelect(
                'eventUpdateEmails',
                'Event update emails',
                $user['eventUpdateEmails'] ?? 'always'
            );
            foreach (lanlistEventUpdateEmailOptions() as $value => $label) {
                $eventUpdates->addOption($label, $value);
            }
            $eventUpdates->description = 'When someone edits an event for your organizer.';
            $this->addElement($eventUpdates);
        }

        if ($this->canEditAdminFields) {
            $this->addElement(new ElementHtml(null, null, 'Admin fields'));

            if ($this->canChangeGroup) {
                $this->addElement($this->getGroupSelectionElement($user['group']));
            }
            $this->addElement(FormHelpers::getOrganizerList(true, true));
            $this->getElement('organizer')->setValue($user['organization']);
            $this->addElement(new ElementPassword('password', 'New Password'));
            $this->getElement('password')->setOptional(true);
        }

        $this->addDefaultButtons('Save user');
    }

    private function getGroupSelectionElement($currentGroup)
    {
        global $db;

        $el = new ElementSelect('group', 'Primary group');

        $sql = 'SELECT g.id, g.title FROM groups g';
        $stmt = $db->prepare($sql);
        $stmt->execute();

        foreach ($stmt->fetchAll() as $group) {
            // Only admins can make someone an admin.
            if ((int) $group['id'] === (int) ADMIN_GID && !Session::hasPriv('SUPERUSER') && (int) $currentGroup !== (int) ADMIN_GID) {
                continue;
            }
            $el->addOption($group['title'], $group['id']);
        }

        $el->setValue($currentGroup);

        return $el;
    }

    /** Whose record this is: the requested uid for EDIT_USER holders, otherwise always your own. */
    private function targetUserId(): int
    {
        if (Session::getUser()->hasPriv('EDIT_USER') && isset($_REQUEST['formEditUser-uid'])) {
            return (int) $_REQUEST['formEditUser-uid'];
        }

        return (int) Session::getUser()->getId();
    }

    private function getUser()
    {
        global $db;

        $id = $this->targetId > 0 ? $this->targetId : $this->targetUserId();

        $sql = 'SELECT u.* FROM users u WHERE id = :id';
        $stmt = $db->prepare($sql);
        $stmt->bindValue(':id', $id);
        $stmt->execute();

        $user = $stmt->fetchRow();

        return $user;
    }

    public function changePassword($newPassword)
    {
        global $authBackend;

        $sql = 'UPDATE users SET password = :password WHERE id = :id';
        $stmt = DatabaseFactory::getInstance()->prepare($sql);
        $stmt->bindValue(':id', $this->targetId, \PDO::PARAM_INT);
        $stmt->bindValue(':password', $authBackend->hashPassword($newPassword));
        $stmt->execute();
    }

    protected function validateExtended()
    {
        if ($this->canChangeGroup) {
            $group = (int) $this->getElementValue('group');
            $currentGroup = (int) ($this->getUser()['group'] ?? 0);

            if ($group === (int) ADMIN_GID && $currentGroup !== (int) ADMIN_GID && !Session::hasPriv('SUPERUSER')) {
                $this->setElementError('group', 'Only admins can make someone an admin.');
            }
        }
    }

    public function process()
    {
        global $db;

        $targetGroup = $this->canChangeGroup
            ? (int) $this->getElementValue('group')
            : (int) $this->getUser()['group'];

        $sql = 'UPDATE users SET `group` = :group, email = :email, organization = :organizer, usernameSteam = :usernameSteam, discordUser = :discordUser';
        if ($this->showModeratorNewsletterFrequency && $targetGroup === MODERATOR_GID) {
            $frequency = $this->getElementValue('moderatorNewsletterFrequency');
            if (!array_key_exists($frequency, lanlistModeratorNewsletterFrequencyOptions())) {
                $frequency = 'daily';
            }

            $sql .= ', moderatorNewsletterFrequency = :moderatorNewsletterFrequency';
        }

        if ($this->showOrganizerEmailPreferences) {
            $organizerUpdateEmails = $this->getElementValue('organizerUpdateEmails');
            if (!array_key_exists($organizerUpdateEmails, lanlistOrganizerUpdateEmailOptions())) {
                $organizerUpdateEmails = 'always';
            }

            $eventUpdateEmails = $this->getElementValue('eventUpdateEmails');
            if (!array_key_exists($eventUpdateEmails, lanlistEventUpdateEmailOptions())) {
                $eventUpdateEmails = 'always';
            }

            $sql .= ', organizerUpdateEmails = :organizerUpdateEmails, eventUpdateEmails = :eventUpdateEmails';
        }

        $sql .= ' WHERE id = :id';

        $stmt = $db->prepare($sql);
        // The user fixed when the form was built: never the posted uid, which anyone can change.
        $stmt->bindValue(':id', $this->targetId, \PDO::PARAM_INT);
        $stmt->bindValue(':email', trim((string) $this->getElementValue('email')));
        $stmt->bindValue(':usernameSteam', $this->getElementValue('usernameSteam'));
        $stmt->bindValue(':discordUser', $this->getElementValue('discordUser'));

        if ($this->showModeratorNewsletterFrequency && $targetGroup === MODERATOR_GID) {
            $stmt->bindValue(':moderatorNewsletterFrequency', $frequency);
        }

        if ($this->showOrganizerEmailPreferences) {
            $stmt->bindValue(':organizerUpdateEmails', $organizerUpdateEmails);
            $stmt->bindValue(':eventUpdateEmails', $eventUpdateEmails);
        }

        if ($this->canEditAdminFields) {
            $userBefore = $this->getUser();
            $uid = $this->targetId;
            $newOrganizer = (int) $this->getElementValue('organizer');
            $newGroup = $targetGroup;

            $stmt->bindValue(':organizer', $newOrganizer);
            $stmt->bindValue(':group', $newGroup);
            $stmt->execute();

            $details = 'User ' . $userBefore['username'] . ' (' . $uid . ') edited by '
                . Session::getUser()->getUsername();
            if ((int) $userBefore['organization'] !== $newOrganizer) {
                $details .= '; organization ' . $userBefore['organization'] . ' → ' . $newOrganizer;
            }
            if ((int) $userBefore['group'] !== $newGroup) {
                $details .= '; group ' . $userBefore['group'] . ' → ' . $newGroup;
            }

            $newPassword = $this->getElementValue('password');

            if (!empty($newPassword)) {
                $this->changePassword($newPassword);
                $details .= '; password changed';
            }

            $logMeta = ['relatedUser' => $uid];
            if ($newOrganizer > 0) {
                $logMeta['relatedOrganizer'] = $newOrganizer;
            }
            Logger::messageAudit($details, 'EDIT_USER', $logMeta);

            redirect(url('user', ['id' => $uid]), 'User edited.');
        } else {
            $userBefore = $this->getUser();
            $uid = (int) $userBefore['id'];
            $stmt->bindValue(':organizer', $userBefore['organization']);
            $stmt->bindValue(':group', $userBefore['group']);
            $stmt->execute();

            $userAfter = [
                'email' => trim((string) $this->getElementValue('email')),
                'usernameSteam' => (string) $this->getElementValue('usernameSteam'),
                'discordUser' => (string) $this->getElementValue('discordUser'),
            ];

            if ($this->showModeratorNewsletterFrequency && $targetGroup === MODERATOR_GID) {
                $userAfter['moderatorNewsletterFrequency'] = $frequency;
            }

            if ($this->showOrganizerEmailPreferences) {
                $userAfter['organizerUpdateEmails'] = $organizerUpdateEmails;
                $userAfter['eventUpdateEmails'] = $eventUpdateEmails;
            }

            $changeSummary = lanlistFormatUserProfileChangeSummary($userBefore, $userAfter);
            if ($changeSummary !== '') {
                Logger::messageAudit(
                    'User ' . $userBefore['username'] . ' (' . $uid . ') updated profile: ' . $changeSummary,
                    'EDIT_USER_PROFILE',
                    ['relatedUser' => $uid]
                );
            }

            Session::getUser()->getData('username', false);

            redirect('account.php?', 'Updated profile');
        }
    }
}
