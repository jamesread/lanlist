<?php

/*
 * Users' email settings: the options, who receives what, and the profile change summary.
 * Loaded for every page by misc.php.
 */

function lanlistModeratorNewsletterFrequencyOptions(): array
{
    return [
        'daily' => 'Daily',
        'fridays_only' => 'Fridays only',
        'never' => 'Never',
    ];
}

function lanlistOrganizerUpdateEmailOptions(): array
{
    return [
        'always' => 'Always',
        'never' => 'Never',
    ];
}

function lanlistEventUpdateEmailOptions(): array
{
    return [
        'always' => 'Always',
        'never' => 'Never',
    ];
}

/**
 * @param array<string, mixed> $before
 * @param array<string, mixed> $after
 */
function lanlistFormatUserProfileChangeSummary(array $before, array $after): string
{
    $changes = [];

    $stringFields = [
        'email' => 'email',
        'usernameSteam' => 'Steam username',
        'discordUser' => 'Discord user ID',
    ];

    foreach ($stringFields as $field => $label) {
        if (!array_key_exists($field, $after)) {
            continue;
        }

        $old = trim((string) ($before[$field] ?? ''));
        $new = trim((string) ($after[$field] ?? ''));
        if ($old === $new) {
            continue;
        }

        if ($new === '') {
            $changes[] = $label . ' cleared';
        } elseif ($old === '') {
            $changes[] = $label . ' set';
        } else {
            $changes[] = $label . ' changed';
        }
    }

    $optionFields = [
        'moderatorNewsletterFrequency' => [
            'label' => 'moderator newsletter',
            'options' => lanlistModeratorNewsletterFrequencyOptions(),
        ],
        'organizerUpdateEmails' => [
            'label' => 'organizer update emails',
            'options' => lanlistOrganizerUpdateEmailOptions(),
        ],
        'eventUpdateEmails' => [
            'label' => 'event update emails',
            'options' => lanlistEventUpdateEmailOptions(),
        ],
    ];

    foreach ($optionFields as $field => $config) {
        if (!array_key_exists($field, $after)) {
            continue;
        }

        $old = (string) ($before[$field] ?? '');
        $new = (string) ($after[$field] ?? '');
        if ($old === $new) {
            continue;
        }

        $oldLabel = $config['options'][$old] ?? $old;
        $newLabel = $config['options'][$new] ?? $new;
        $changes[] = $config['label'] . ' ' . $oldLabel . ' ? ' . $newLabel;
    }

    return implode('; ', $changes);
}

function lanlistUserReceivesOrganizerUpdateEmails(array $user): bool
{
    return ($user['organizerUpdateEmails'] ?? 'always') !== 'never';
}

function lanlistUserReceivesEventUpdateEmails(array $user): bool
{
    return ($user['eventUpdateEmails'] ?? 'always') !== 'never';
}

function lanlistUserReceivesModeratorNewsletterToday(array $user): bool
{
    $frequency = $user['moderatorNewsletterFrequency'] ?? 'daily';

    if ($frequency === 'never') {
        return false;
    }

    if ($frequency === 'fridays_only') {
        return (int) date('N') === 5;
    }

    return true;
}
