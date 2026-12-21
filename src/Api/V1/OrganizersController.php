<?php

declare(strict_types=1);

namespace Lanlist\Api\V1;

use Lanlist\Api\App;
use Lanlist\Api\Auth;
use Lanlist\Api\Result;
use libAllure\Logger;
use OliveTin\Api\OliveTinApiException;

/** Organizer actions: delete, mark last checked, queue a favicon fetch (were misc.php actions). */
final class OrganizersController
{
    private const FAVICON_RETURN = 'moderation-rando.php';

    public function delete(int $id): Result
    {
        $user = Auth::requirePriv('DELETE_ORGANIZER');

        $org = fetchOrganizer($id);

        $stmt = App::db()->prepare('DELETE FROM organizers WHERE id = :id LIMIT 1');
        $stmt->execute([
            ':id' => $id,
        ]);

        Logger::messageAudit(
            'Organizer ' . $org['title'] . ' (' . $id . ') deleted by ' . $user->getUsername(),
            'DELETE_ORGANIZER',
            ['relatedOrganizer' => $id]
        );

        return Result::action('Organizer deleted', url('organizers'));
    }

    /** @param bool $returnToOrganizer redirect to the organizer page (else the moderator control panel) */
    public function markLastChecked(int $id, bool $returnToOrganizer): Result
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
        $redirectUrl = $returnToOrganizer ? url('organizer', ['id' => $organizerId]) : 'siteChecks.php';

        return Result::action('Updated last checked field for organizer: ' . $organizer['title'], $redirectUrl);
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
            self::FAVICON_RETURN,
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
