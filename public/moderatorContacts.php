<?php

/*
 * Organizer contacts for moderators (organizer_contacts.php): approve or reject what crawlers found
 * (only approved email addresses get the "claim your listing" invitation), and add contacts by hand.
 */

require_once 'includes/common.php';
require_once 'includes/functionality/organizer_contacts.php';

requirePriv('MODERATOR');

$back = url('moderation.contacts');

if (isset($_POST['action'])) {
    lanlistRequireCsrfPost();

    switch ($_POST['action']) {
        case 'approve':
        case 'reject':
        case 'block':
            $contact = lanlistFetchOrganizerContact(fromRequestRequireInt('id'));
            if ($contact === null) {
                redirect($back, 'That contact no longer exists.');
            }
            lanlistReviewOrganizerContact($contact, $_POST['action'] === 'approve', $_POST['action'] === 'block');
            $returnTo = ($_POST['return'] ?? '') === 'organizer' ? url('organizer', ['id' => $contact['organizerId'], 'title' => $contact['organizerTitle']]) . '#organizer-contacts' : $back;
            redirect($returnTo, $_POST['action'] === 'approve' ? 'Contact approved.' : ($_POST['action'] === 'block' ? 'Contact rejected, and the address blocked.' : 'Contact rejected.'));
            break;
        case 'add':
            $organizer = fetchOrganizer(fromRequestRequireInt('organizerId'));
            $kind = (string) ($_POST['kind'] ?? '');
            $returnTo = url('organizer', ['id' => $organizer['id'], 'title' => $organizer['title']]) . '#organizer-contacts';
            if (!isset(LANLIST_CONTACT_KINDS[$kind])) {
                redirect($returnTo, 'Choose what kind of contact it is.');
            }
            [$value, $error] = lanlistNormalizeContactValue($kind, (string) ($_POST['value'] ?? ''));
            $sourceUrl = trim((string) ($_POST['sourceUrl'] ?? ''));
            if ($error === null && $sourceUrl !== '' && (mb_strlen($sourceUrl) > 1024 || !preg_match('#^https?://#i', $sourceUrl))) {
                $error = 'The source must be an http(s) URL.';
            }
            if ($error !== null) {
                redirect($returnTo, $error);
            }
            $result = lanlistAddOrganizerContact($organizer, [
                'kind' => $kind,
                'value' => $value,
                'label' => mb_substr(trim((string) ($_POST['label'] ?? '')), 0, 64) ?: null,
                'sourceUrl' => $sourceUrl === '' ? null : $sourceUrl,
                'note' => null,
            ]);
            redirect($returnTo, $result['created'] ? 'Contact added.' : 'The organizer already has that contact.');
            break;
    }
}

define('TITLE', 'Organizer contacts');
require_once 'includes/widgets/header.php';

$status = in_array($_GET['status'] ?? 'pending', LANLIST_CONTACT_STATUSES, true) ? ($_GET['status'] ?? 'pending') : 'pending';
$tpl->assign('status', $status);
$tpl->assign('contacts', lanlistFetchContactsByStatus($status, 200));
$tpl->assign('contactKinds', LANLIST_CONTACT_KINDS);
$tpl->assign('contactCanApprove', lanlistUserCanApproveContacts());
$tpl->assign('invitesEnabled', lanlistContactInvitesEnabled());
$tpl->display('moderatorContacts.tpl');

require_once 'includes/widgets/footer.php';
