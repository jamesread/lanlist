<?php

/*
 * Sending email: inline over SMTP, via the outbox, and to groups of users.
 * Loaded by misc.php.
 */

use libAllure\Logger;
use libAllure\DatabaseFactory;

function sendEmailToAdmins($content, $subject)
{
    return sendEmailToGroup(ADMIN_GID, $content, $subject);
}

function sendEmailToGroup($groupId, $content, $subject)
{
    global $db;

    $sql = 'SELECT id, username, email FROM users WHERE `group` = :group';
    $stmt = $db->prepare($sql);
    $stmt->bindValue(':group', intval($groupId));
    $stmt->execute();

    foreach ($stmt->fetchAll() as $user) {
        sendEmail($user['email'], $content, $subject);
    }
}

/**
 * @return int number of emails sent
 */
function sendModeratorNewsletter($content, $subject): int
{
    global $db;

    $sql = 'SELECT id, username, email, moderatorNewsletterFrequency FROM users WHERE `group` = :moderator_gid OR `group` = :admin_gid';
    $stmt = $db->prepare($sql);
    $stmt->bindValue(':moderator_gid', MODERATOR_GID);
    $stmt->bindValue(':admin_gid', ADMIN_GID);
    $stmt->execute();

    $sentCount = 0;

    $recipients = [];

    foreach ($stmt->fetchAll() as $user) {
        if (!lanlistUserReceivesModeratorNewsletterToday($user)) {
            continue;
        }

        $recipients[] = $user;
    }

    if (PHP_SAPI === 'cli') {
        if ($recipients === []) {
            fwrite(STDOUT, "newsletter recipients: none\n");
        } else {
            foreach ($recipients as $user) {
                fwrite(STDOUT, 'newsletter recipient username=' . $user['username'] . ' email=' . $user['email'] . "\n");
            }
        }
    }

    foreach ($recipients as $user) {
        sendEmail($user['email'], $content, $subject);
        $sentCount++;
    }

    return $sentCount;
}

function lanlistStandardEmailFooterHtml(): string
{
    $profileUrl = htmlspecialchars(SITE_BASE_URL . '/formHandler.php?formClazz=FormEditUser', ENT_QUOTES, 'UTF-8');
    $discordUrl = htmlspecialchars('https://discord.gg/jhYWWpNJ3v', ENT_QUOTES, 'UTF-8');
    $siteTitle = htmlspecialchars(SITE_TITLE, ENT_QUOTES, 'UTF-8');

    return '<p><small>'
        . '&mdash; ' . $siteTitle . '<br />'
        . 'Manage email settings in <a href="' . $profileUrl . '">your profile</a>.<br />'
        . 'Questions? Join the <a href="' . $discordUrl . '">TechnoWax Discord</a> server (#lanlist channel).'
        . '</small></p>';
}

/** Extra headers sendEmail() may add, e.g. for one-click unsubscribe (RFC 8058). */
const LANLIST_EMAIL_EXTRA_HEADERS = ['List-Unsubscribe', 'List-Unsubscribe-Post'];

/**
 * @param array<string, string> $extraHeaders only names in LANLIST_EMAIL_EXTRA_HEADERS, values without line breaks
 */
function sendEmail($recipient, $content, $subject = 'Notification', $includeStandardFooter = true, array $extraHeaders = [])
{
    $extraHeaders = lanlistEmailExtraHeaders($extraHeaders);
    $subject = SITE_TITLE . ' - ' . $subject;
    // Addresses saved with stray spaces (e.g. pasted with a trailing space) would fail the check below.
    $recipient = trim((string) $recipient);

    if (empty($content)) {
        throw new Exception('Cannot send a blank email');
    }

    if (empty($recipient) || !filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
        Logger::messageWarning('Not sending email, invalid recipient: ' . $recipient, 'SEND_EMAIL_INVALID');
        return;
    }

    $content = wordwrap($content);

    if ($includeStandardFooter) {
        $content .= lanlistStandardEmailFooterHtml();
    }

    if (lanlistIsTestMode()) {
        lanlistTestModeAppendLog('LANLIST_TEST_MAIL_LOG', ['to' => $recipient, 'subject' => $subject, 'content' => $content, 'headers' => $extraHeaders]);
        return;
    }

    // EMAIL_DELIVERY = 'olivetin': queue for scripts/run-email-send.php instead of SMTP during the page load.
    require_once __DIR__ . '/email_outbox.php';
    if (lanlistEmailShouldQueue()) {
        try {
            lanlistEmailOutboxQueue($recipient, $subject, $content, $extraHeaders);
            return;
        } catch (Throwable $e) {
            Logger::messageWarning('Email queue failed, sending inline instead: ' . $e->getMessage(), 'SEND_EMAIL_QUEUE_ERROR');
        }
    }

    lanlistDeliverEmail($recipient, $content, $subject, $extraHeaders);
}

/**
 * The allowed extra headers, with line breaks removed (no header injection).
 *
 * @param array<mixed> $headers
 * @return array<string, string>
 */
function lanlistEmailExtraHeaders(array $headers): array
{
    $clean = [];
    foreach ($headers as $name => $value) {
        if (in_array($name, LANLIST_EMAIL_EXTRA_HEADERS, true) && is_string($value)) {
            $clean[$name] = str_replace(["\r", "\n"], '', $value);
        }
    }

    return $clean;
}

/**
 * Send a fully prepared email over SMTP now (subject prefix, wrapping and footer already applied),
 * then record it in email_log and the logs table. Used inline by sendEmail() and by the outbox sender.
 * The SMTP connection is reused across calls in the same process.
 *
 * @return string|null null on success (or when SEND_EMAIL is off), otherwise the error message.
 */
function lanlistDeliverEmail(string $recipient, string $content, string $subject, array $extraHeaders = []): ?string
{
    static $smtp = null;

    if (lanlistIsTestMode()) {
        lanlistTestModeAppendLog('LANLIST_TEST_MAIL_LOG', ['to' => $recipient, 'subject' => $subject, 'content' => $content]);
        return null;
    }

    if (SEND_EMAIL) {
        require_once 'Mail.php';
        require_once 'Mail/smtp.php';

        if ($smtp === null) {
            $smtp = new Mail_smtp([
                'host' => SMTP_HOST,
                'port' => SMTP_PORT,
                'auth' => true,
                'username' => SMTP_USER,
                'password' => SMTP_PASS,
                'persist' => true,
            ]);
        }

        $headers = array(
            'From' => '"' . SITE_TITLE . '" <' . EMAIL_ADDRESS . '>',
            'To' => '<' . $recipient . '>',
            'Reply-To' => '"' . EMAIL_REPLY_TO_NAME . '" <' . EMAIL_REPLY_TO_ADDRESS . '>',
            // RFC 2047 encoding, so subjects with event names like "Kadıköy" arrive intact.
            'Subject' => mb_encode_mimeheader($subject, 'UTF-8', 'B', "\r\n"),
            'MIME-Version' => '1.0',
            'Content-Type' => 'text/html; charset=UTF-8',
            'Content-Transfer-Encoding' => '8bit',
        ) + lanlistEmailExtraHeaders($extraHeaders);

        $smtpResult = $smtp->send('<' . $recipient . '>', $headers, $content);

        if (is_object($smtpResult) && get_class($smtpResult) == 'PEAR_Error') {
            $error = 'Email error ' . $smtpResult->message;
            Logger::messageWarning($error . ' (to ' . $recipient . ', subject: ' . $subject . ')', 'SEND_EMAIL_ERROR');
            $smtp = null; // reconnect on the next attempt

            return $error;
        }
    }

    $logMeta = null;
    $recipientUserStmt = DatabaseFactory::getInstance()->prepare('SELECT id FROM users WHERE email = :email LIMIT 1');
    $recipientUserStmt->bindValue(':email', $recipient);
    $recipientUserStmt->execute();
    $recipientUserRow = $recipientUserStmt->fetchRow();
    if ($recipientUserRow !== false) {
        $recipientUserId = (int) $recipientUserRow['id'];
        if ($recipientUserId > 0) {
            $logMeta = ['relatedUser' => $recipientUserId];
        }
    }

    Logger::messageDebug('Sending email to ' . $recipient . ', subject: ' . $subject, 'SEND_EMAIL', $logMeta);

    $sql = 'INSERT INTO email_log (subject, emailAddress, sent) VALUES (:subject, :emailAddress, now())';
    $stmt = DatabaseFactory::getInstance()->prepare($sql);
    $stmt->bindValue(':emailAddress', $recipient);
    $stmt->bindValue(':subject', $subject);
    $stmt->execute();

    return null;
}
