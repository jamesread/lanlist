<?php

/*
 * Organizers' logo and favicon files and their URLs.
 * Loaded by misc.php.
 */

use libAllure\ElementFile;
use libAllure\Logger;

function lanlistOrganizerFaviconPath(int $organizerId): string
{
    return 'resources/images/organizer-favicons/' . $organizerId . '.png';
}

/**
 * Whether a collected favicon PNG exists (and is non-empty) for the organizer. A missing file means
 * the favicon job has not run yet or the fetch failed. Cached per request.
 */
function lanlistOrganizerHasFavicon($organizerId): bool
{
    static $cache = [];

    $organizerId = (int) $organizerId;
    if ($organizerId <= 0) {
        return false;
    }

    if (!array_key_exists($organizerId, $cache)) {
        $fsPath = dirname(__DIR__, 2) . '/' . lanlistOrganizerFaviconPath($organizerId);
        $cache[$organizerId] = is_file($fsPath) && filesize($fsPath) > 0;
    }

    return $cache[$organizerId];
}

/**
 * URL of the organizer's favicon, or a generic LAN party icon when the favicon is missing (failed fetch).
 */
function lanlistOrganizerFaviconUrl($organizerId): string
{
    if (lanlistOrganizerHasFavicon($organizerId)) {
        return lanlistOrganizerFaviconPath((int) $organizerId);
    }

    return 'resources/images/icons/lanparty.png';
}

/**
 * Whether the organizer's banner/logo JPG exists (and is non-empty) on disk. Cached per request.
 */
function lanlistOrganizerHasLogo($organizerId): bool
{
    static $cache = [];

    $organizerId = (int) $organizerId;
    if ($organizerId <= 0) {
        return false;
    }

    if (!array_key_exists($organizerId, $cache)) {
        $fsPath = dirname(__DIR__, 2) . '/' . getOrganizerLogoUrl($organizerId);
        $cache[$organizerId] = is_file($fsPath) && filesize($fsPath) > 0;
    }

    return $cache[$organizerId];
}

function getOrganizerLogoUrl($organizerId)
{
    $organizerId = intval($organizerId);
    $baseUrl = 'resources/images/organizer-logos/';

    return $baseUrl . $organizerId . '.jpg';
}

/**
 * A banner upload field for $organizerId: the edit organizer form and the banner API share it, so an
 * upload is checked, scaled (at most 810x306) and saved the same way from both.
 */
function lanlistConfigureOrganizerBannerField(ElementFile $banner, int $organizerId): ElementFile
{
    $banner->tempDir = UPLOAD_TEMP_DIR;
    $banner->destinationDir = 'resources/images/organizer-logos/';
    $banner->destinationFilename = $organizerId . '.jpg';
    $banner->setMaxImageBounds(810, 306);

    return $banner;
}

/**
 * Save a validated banner upload (see lanlistConfigureOrganizerBannerField()) and mark the organizer's
 * banner valid. Logs the outcome as ORGANIZER_BANNER_SAVE.
 *
 * @return string|null null when saved (or nothing was uploaded), otherwise why it was not
 */
function lanlistSaveOrganizerBanner(ElementFile $banner, int $organizerId, string $username): ?string
{
    if (!$banner->wasAnythingUploaded()) {
        return null;
    }

    $destDir = $banner->destinationDir;
    $destPath = $destDir . DIRECTORY_SEPARATOR . $banner->destinationFilename;
    $logMeta = ['relatedOrganizer' => $organizerId];
    $context = ' (organizer ' . $organizerId . ', user ' . $username . ')';

    if (!is_dir($destDir)) {
        $error = 'destination directory does not exist: ' . $destDir;
        Logger::messageWarning('Organizer banner save failed: ' . $error . $context, 'ORGANIZER_BANNER_SAVE', $logMeta);

        return $error;
    }

    if (!is_writable($destDir)) {
        $error = 'permission denied writing to ' . $destDir;
        Logger::messageWarning('Organizer banner save failed: ' . $error . $context, 'ORGANIZER_BANNER_SAVE', $logMeta);

        return $error;
    }

    $phpError = null;
    set_error_handler(static function ($severity, $message) use (&$phpError) {
        $phpError = $message;
        return true;
    });
    try {
        $banner->savePng();
    } finally {
        restore_error_handler();
        lanlistDeleteUploadTempFile($banner);
    }

    clearstatcache(true, $destPath);

    if ($phpError !== null || !is_file($destPath)) {
        $error = $phpError ?? 'file was not written (possible disk full or permission denied)';
        Logger::messageWarning(
            'Organizer banner save failed: ' . $error . ' (path ' . $destPath . ', organizer ' . $organizerId . ', user ' . $username . ')',
            'ORGANIZER_BANNER_SAVE',
            $logMeta
        );

        return $error;
    }

    Logger::messageNormal('Organizer banner saved to ' . $destPath . $context, 'ORGANIZER_BANNER_SAVE', $logMeta);

    global $db;
    $stmt = $db->prepare('UPDATE organizers SET validBanner = 1 WHERE id = :id LIMIT 1');
    $stmt->bindValue(':id', $organizerId, \PDO::PARAM_INT);
    $stmt->execute();

    return null;
}

/**
 * Adds logoUrl (the banner, or null when there is none) and faviconUrl (the collected favicon when
 * enabled, falling back if the fetch failed, else the default icon) for the organizer heading.
 *
 * @param array<string, mixed> $organizer a fetchOrganizer() row
 * @return array<string, mixed>
 */
function lanlistAddOrganizerImageUrls(array $organizer): array
{
    $organizer['logoUrl'] = !empty((int) ($organizer['validBanner'] ?? 0))
        ? getOrganizerLogoUrl($organizer['id'])
        : null;
    $organizer['faviconUrl'] = !empty((int) ($organizer['useFavicon'] ?? 0))
        ? lanlistOrganizerFaviconUrl($organizer['id'])
        : 'resources/images/icons/lanparty.png';

    return $organizer;
}

/**
 * libAllure copies each upload to a file in UPLOAD_TEMP_DIR and never deletes it, so every banner
 * upload used to leave a copy behind. Remove it once the banner is saved (or failed to save).
 */
function lanlistDeleteUploadTempFile(ElementFile $file): void
{
    $tempName = (new \ReflectionProperty(ElementFile::class, 'tempName'))->getValue($file);
    if (!is_string($tempName) || $tempName === '') {
        return;
    }

    $tempDir = realpath((string) $file->tempDir);
    $path = realpath($tempName);
    if ($tempDir !== false && $path !== false && str_starts_with($path, $tempDir . DIRECTORY_SEPARATOR) && is_file($path)) {
        @unlink($path);
    }
}

