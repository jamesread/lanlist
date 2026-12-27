<?php

declare(strict_types=1);

namespace Lanlist\Api\V1;

use Lanlist\Api\ApiException;
use Lanlist\Api\App;
use Lanlist\Api\Auth;
use Lanlist\Api\Result;
use libAllure\Logger;
use OliveTin\Api\OliveTinApiException;

/** Organizer actions: delete, mark last checked or stale, upload a banner, queue a favicon fetch. */
final class OrganizersController
{
    public function delete(int $id): Result
    {
        $user = Auth::requirePriv('DELETE_ORGANIZER');

        $org = fetchOrganizer($id);

        $stmt = App::db()->prepare('DELETE FROM organizers WHERE id = :id LIMIT 1');
        $stmt->execute([
            ':id' => $id,
        ]);

        // Its contact details, and the record of emails to them, go with it (the privacy policy keeps
        // them only while it is listed). Unsubscribed addresses stay suppressed.
        App::db()->prepare('DELETE FROM organizer_contacts WHERE organizerId = :id')->execute([':id' => $id]);
        App::db()->prepare('DELETE FROM organizer_contact_emails WHERE organizerId = :id')->execute([':id' => $id]);

        Logger::messageAudit(
            'Organizer ' . $org['title'] . ' (' . $id . ') deleted by ' . $user->getUsername(),
            'DELETE_ORGANIZER',
            ['relatedOrganizer' => $id]
        );

        return Result::action('Organizer deleted', url('organizers'));
    }

    /** Where an HTML caller goes after a moderation action: 'organizer', 'random' (the next organizer) or the control panel. */
    private static function moderationReturn(string $return, int $organizerId): string
    {
        return match ($return) {
            'organizer' => url('organizer', ['id' => $organizerId]),
            'random' => url('moderation.random'),
            default => url('moderation'),
        };
    }

    /**
     * Records that a moderator checked the organizer (no events to add). JSON callers also get the new
     * lastChecked value, so the page can show it without reloading.
     *
     * @param string $return see moderationReturn()
     */
    public function markLastChecked(int $id, string $return = ''): Result
    {
        $user = Auth::requirePriv('MODERATOR');

        $organizer = fetchOrganizer($id);

        $stmt = App::db()->prepare('UPDATE organizers SET lastChecked = now() WHERE id = :id');
        $stmt->bindValue(':id', $organizer['id']);
        $stmt->execute();

        Logger::messageNormal(
            'Organizer ' . $organizer['title'] . ' (' . $organizer['id'] . ') lastChecked updated by '
            . $user->getUsername() . ' (moderator control panel)',
            'ORGANIZER_LAST_CHECKED',
            ['relatedOrganizer' => (int) $organizer['id']]
        );

        $organizerId = (int) $organizer['id'];
        $message = 'Updated last checked field for organizer: ' . $organizer['title'];

        $stmt = App::db()->prepare('SELECT lastChecked FROM organizers WHERE id = :id');
        $stmt->bindValue(':id', $organizerId);
        $stmt->execute();
        $row = $stmt->fetch();

        return Result::action(
            $message,
            self::moderationReturn($return, $organizerId),
            ['ok' => true, 'message' => $message, 'lastChecked' => is_array($row) ? $row['lastChecked'] : null]
        );
    }

    /**
     * Marks the whole organizer as stale (assumedStale), which takes it out of the random moderation queue.
     *
     * @param string $return see moderationReturn(); defaults to the next organizer in the queue
     */
    public function markStale(int $id, string $return = 'random'): Result
    {
        $user = Auth::requirePriv('MODERATOR');

        $organizer = fetchOrganizer($id);
        $organizerId = (int) $organizer['id'];

        $stmt = App::db()->prepare('UPDATE organizers SET assumedStale = now() WHERE id = :id');
        $stmt->bindValue(':id', $organizerId);
        $stmt->execute();

        Logger::messageNormal(
            'Organizer ' . $organizer['title'] . ' (' . $organizerId . ') marked stale by ' . $user->getUsername(),
            'MODERATION_MARK_STALE',
            ['relatedOrganizer' => $organizerId]
        );

        return Result::action('Marked organizer as stale: ' . $organizer['title'], self::moderationReturn($return, $organizerId));
    }

    /**
     * The organizer's own users (or moderators) say it isn't planning any more events: sets assumedStale, which
     * stops nag emails and takes it out of the moderation queue. Refused while it has upcoming events.
     */
    public function markInactive(int $id): Result
    {
        $user = $this->requireCanEditOrganizer($id);
        $organizer = fetchOrganizer($id);
        $organizerId = (int) $organizer['id'];
        $url = url('organizer', ['id' => $organizerId, 'title' => $organizer['title']]);

        if (!empty($organizer['assumedStale'])) {
            return Result::action($organizer['title'] . ' is already marked as inactive.', $url);
        }

        if (fetchOrganizerUpcomingEventCount($organizerId) > 0) {
            throw ApiException::conflict(
                $organizer['title'] . ' has upcoming events, so it can\'t be marked as inactive. Delete or move them first.'
            );
        }

        return $this->setInactive($organizer, true, $user->getUsername(), $url);
    }

    /** Undoes markInactive() (or a moderator's "stale"): the organizer is active again. */
    public function markActive(int $id): Result
    {
        $user = $this->requireCanEditOrganizer($id);
        $organizer = fetchOrganizer($id);
        $url = url('organizer', ['id' => (int) $organizer['id'], 'title' => $organizer['title']]);

        if (empty($organizer['assumedStale'])) {
            return Result::action($organizer['title'] . ' is already active.', $url);
        }

        return $this->setInactive($organizer, false, $user->getUsername(), $url);
    }

    private function requireCanEditOrganizer(int $id): \libAllure\User
    {
        $user = Auth::requireLogin();

        App::load('inline_edit.php');
        if (!lanlistUserCanEditOrganizer($id)) {
            throw ApiException::forbidden('You do not have permission to edit this organization.');
        }

        return $user;
    }

    /** @param array<string, mixed> $organizer */
    private function setInactive(array $organizer, bool $inactive, string $username, string $url): Result
    {
        $organizerId = (int) $organizer['id'];
        $before = $organizer['assumedStale'];

        $stmt = App::db()->prepare('UPDATE organizers SET assumedStale = ' . ($inactive ? 'NOW()' : 'NULL') . ' WHERE id = :id LIMIT 1');
        $stmt->bindValue(':id', $organizerId);
        $stmt->execute();

        Logger::messageNormal(
            'Organizer ' . $organizer['title'] . ' (' . $organizerId . ') marked ' . ($inactive ? 'inactive' : 'active again') . ' by ' . $username,
            $inactive ? 'ORGANIZER_MARK_INACTIVE' : 'ORGANIZER_MARK_ACTIVE',
            ['relatedOrganizer' => $organizerId]
        );

        $after = fetchOrganizer($organizerId)['assumedStale'];
        App::load('edit_notifications.php');
        lanlistSendInlineOrganizerEditNotification($organizerId, 'Inactive since', $before, $after, null, $username);

        return Result::action(
            $inactive
                ? 'Marked ' . $organizer['title'] . ' as inactive. We won\'t remind you to add events until it is active again.'
                : 'Marked ' . $organizer['title'] . ' as active again.',
            $url
        );
    }

    /**
     * Replaces the organizer's banner with the uploaded image (form field "banner"), scaled and saved as the
     * edit organizer form does, and tells the organizer's users as an edit would. JSON callers get the new
     * image URL (cache-busted) to show it straight away.
     */
    public function uploadBanner(int $id): Result
    {
        $user = Auth::requireLogin();

        App::load('inline_edit.php');
        if (!lanlistUserCanEditOrganizer($id)) {
            throw ApiException::forbidden('You do not have permission to edit this organization.');
        }

        $organizer = fetchOrganizer($id);
        $organizerId = (int) $organizer['id'];

        $banner = lanlistConfigureOrganizerBannerField(new \libAllure\ElementFile('banner', 'Banner image'), $organizerId);
        if (!$banner->wasAnythingUploaded()) {
            throw ApiException::badRequest('No image was uploaded.');
        }

        try {
            $banner->validate();
        } catch (\Throwable $e) {
            throw ApiException::badRequest('Could not read the uploaded image.');
        }
        if (!empty($banner->getValidationError())) {
            throw ApiException::badRequest('Banner not saved: ' . $banner->getValidationError());
        }

        $error = lanlistSaveOrganizerBanner($banner, $organizerId, $user->getUsername());
        if ($error !== null) {
            return Result::action('Banner not saved: ' . $error, url('organizer', ['id' => $organizerId]), null, 500);
        }

        App::load('edit_notifications.php');
        lanlistSendOrganizerEditNotifications($organizerId, $user->getUsername(), [
            ['label' => 'Banner image', 'old' => '(previous image)', 'new' => 'Updated'],
        ]);

        Logger::messageAudit(
            'Organizer ' . $organizer['title'] . ' (' . $organizerId . ') banner updated by: ' . $user->getUsername(),
            'EDIT_ORGANIZER',
            ['relatedOrganizer' => $organizerId]
        );

        $message = 'Banner updated for organizer: ' . $organizer['title'];

        return Result::action($message, url('organizer', ['id' => $organizerId]), [
            'ok' => true,
            'message' => $message,
            'logoUrl' => getOrganizerLogoUrl($organizerId) . '?v=' . time(),
        ]);
    }

    public function enqueueFaviconFetch(int $organizerId): Result
    {
        $user = Auth::requirePriv('MODERATOR');

        App::load('async_jobs.php');
        App::load('olivetin.php');

        $organizerForLog = fetchOrganizer($organizerId);

        $active = lanlistSelectActiveOrganizerFaviconJob($organizerId);
        if ($active !== false) {
            return $this->favicon('Favicon fetch is already queued or running for this organizer (job #' . (int) $active['id'] . ').', 409);
        }

        $bindingId = lanlistOrganizerFaviconOliveTinBindingId();
        if ($bindingId === '') {
            return $this->favicon('OLIVETIN_BINDING_ORGANIZER_FAVICON_FETCH is not set in config.', 503);
        }
        if (!lanlistOliveTinConfigured()) {
            return $this->favicon('OliveTin is not configured (set OLIVETIN_BASE_URL and OLIVETIN_API_KEY).', 503);
        }

        $lockName = 'lanlist_ofav_' . $organizerId;

        $db = App::db();
        $lockHeld = false;

        try {
            $lk = $db->prepare('SELECT GET_LOCK(:lk, 10)');
            $lk->bindValue(':lk', $lockName);
            $lk->execute();
            $lockResult = $lk->fetch(\PDO::FETCH_NUM);
            if (!$lockResult || (int) $lockResult[0] !== 1) {
                return $this->favicon('Could not obtain enqueue lock; try again in a moment.', 409);
            }
            $lockHeld = true;

            $activeUnderLock = lanlistSelectActiveOrganizerFaviconJob($organizerId);
            if ($activeUnderLock !== false) {
                return $this->favicon('Favicon fetch is already queued or running for this organizer (job #' . (int) $activeUnderLock['id'] . ').', 409);
            }

            $metadata = [
                'enqueuedByUserId' => (int) $user->getId(),
                'bindingId' => $bindingId,
                'requestedFrom' => 'moderation.enqueueOrganizerFaviconFetch',
            ];
            $metadataJson = json_encode($metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

            $db->beginTransaction();
            try {
                $ins = $db->prepare(
                    'INSERT INTO async_jobs (job_type, organizer_id, status, metadata)
                     VALUES (:jt, :oid, :st, :meta)'
                );
                $ins->bindValue(':jt', LANLIST_JOB_TYPE_ORGANIZER_FAVICON_FETCH);
                $ins->bindValue(':oid', $organizerId, \PDO::PARAM_INT);
                $ins->bindValue(':st', 'pending');
                $ins->bindValue(':meta', $metadataJson);
                $ins->execute();

                $jobId = (int) $db->lastInsertId();

                $upOrg = $db->prepare('UPDATE organizers SET faviconRefetch = 1 WHERE id = :oid LIMIT 1');
                $upOrg->bindValue(':oid', $organizerId, \PDO::PARAM_INT);
                $upOrg->execute();

                $db->commit();
            } catch (\Throwable $e) {
                $db->rollBack();
                throw $e;
            }

            try {
                $client = lanlistOliveTinClient();
                $started = $client->startAction(
                    $bindingId,
                    [
                        'organizerId' => (string) $organizerId,
                        'jobId' => (string) $jobId,
                    ]
                );
                $traceId = $started['executionTrackingId'] ?? null;
                if (!is_string($traceId) || $traceId === '') {
                    $this->recordFaviconJobError($jobId, 'OliveTin accepted the job but returned no executionTrackingId.');

                    return $this->favicon('Queued job #' . $jobId . ' but could not confirm OliveTin execution id.', 502);
                }

                $proc = $db->prepare(
                    'UPDATE async_jobs SET execution_tracking_id = :tid, status = \'processing\', '
                    . 'started_at = NOW(), error_message = NULL WHERE id = :jid AND job_type = :jt LIMIT 1'
                );
                $proc->bindValue(':tid', $traceId);
                $proc->bindValue(':jid', $jobId, \PDO::PARAM_INT);
                $proc->bindValue(':jt', LANLIST_JOB_TYPE_ORGANIZER_FAVICON_FETCH);
                $proc->execute();

                Logger::messageNormal(
                    'Organizer ' . $organizerForLog['title'] . ' (' . $organizerId . ') favicon fetch job #'
                    . $jobId . ' enqueued by ' . $user->getUsername()
                    . ' (OliveTin: ' . $traceId . ')',
                    'ENQUEUE_ORGANIZER_FAVICON_FETCH',
                    ['relatedOrganizer' => $organizerId]
                );

                return $this->favicon('Favicon fetch job #' . $jobId . ' queued (OliveTin tracking: ' . $traceId . ').', 200);
            } catch (OliveTinApiException | \InvalidArgumentException $e) {
                $this->recordFaviconJobError($jobId, 'dispatch failed: ' . $e->getMessage());

                return $this->favicon(
                    'Job #' . $jobId . ' created but OliveTin dispatch failed. Check OliveTin configuration and error text on the job row.',
                    502
                );
            }
        } finally {
            if ($lockHeld) {
                $rl = $db->prepare('SELECT RELEASE_LOCK(:lk)');
                $rl->bindValue(':lk', $lockName);
                $rl->execute();
            }
        }
    }

    private function favicon(string $message, int $status): Result
    {
        return Result::action(
            $message,
            url('moderation.random'),
            $status < 400 ? ['ok' => true, 'message' => $message] : ['ok' => false, 'error' => $message],
            $status
        );
    }

    private function recordFaviconJobError(int $jobId, string $message): void
    {
        $fail = App::db()->prepare(
            'UPDATE async_jobs SET error_message = :em WHERE id = :jid AND job_type = :jt LIMIT 1'
        );
        $fail->bindValue(':em', substr($message, 0, 62000));
        $fail->bindValue(':jid', $jobId, \PDO::PARAM_INT);
        $fail->bindValue(':jt', LANLIST_JOB_TYPE_ORGANIZER_FAVICON_FETCH);
        $fail->execute();
    }
}
