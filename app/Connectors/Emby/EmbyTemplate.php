<?php

namespace App\Connectors\Emby;

use App\Connectors\ConnectorException;
use App\Models\Service;
use Illuminate\Support\Carbon;

/**
 * The template user of an Emby service (e.g. a disabled user «0_VORLAGE» with all settings): its
 * policy (libraries, permissions, parental limits) and configuration (languages, views, playback)
 * are copied to every user the connector creates, live from Emby or from the snapshot stored in
 * the encrypted connector_config (template_snapshot, captured by «Capture template»).
 *
 * Never copied: the admin flag (always false), the disabled flag (always false), the auth and
 * password reset providers, the device list of the template (all devices are allowed), lockout
 * state and failed logins. Display preferences and the home screen layout are stored per client
 * in Emby (/DisplayPreferences) and are not copied.
 */
final class EmbyTemplate
{
    /**
     * Policy fields that belong to the template user itself or would break the login.
     */
    public const DROPPED_POLICY_KEYS = [
        'AuthenticationProviderId',
        'PasswordResetProviderId',
        'InvalidLoginAttemptCount',
        'EnabledDevices',
        'IsLockedOut',
        'LockedOutDate',
    ];

    /**
     * Policy fields shown as permissions in the summary (label keys are the English texts).
     */
    private const PERMISSIONS = [
        'EnableMediaPlayback' => 'Playback',
        'EnableRemoteAccess' => 'Remote access',
        'EnableContentDownloading' => 'Downloads',
        'EnableSyncTranscoding' => 'Sync with conversion',
        'EnableMediaConversion' => 'Media conversion',
        'EnableAudioPlaybackTranscoding' => 'Audio transcoding',
        'EnableVideoPlaybackTranscoding' => 'Video transcoding',
        'EnablePlaybackRemuxing' => 'Remuxing',
        'EnableLiveTvAccess' => 'Live TV',
        'EnableLiveTvManagement' => 'Live TV management',
        'EnableContentDeletion' => 'Delete media',
        'EnableSubtitleDownloading' => 'Download subtitles',
        'EnableSubtitleManagement' => 'Manage subtitles',
        'EnableRemoteControlOfOtherUsers' => 'Remote control of other users',
        'EnableSharedDeviceControl' => 'Shared device control',
        'EnablePublicSharing' => 'Public sharing',
        'AllowCameraUpload' => 'Camera upload',
        'EnableUserPreferenceAccess' => 'Change own preferences',
    ];

    /**
     * The policy for a new user: the template's, without its own fields, never admin, never disabled.
     *
     * @param  array<string, mixed>  $policy
     * @return array<string, mixed>
     */
    public static function policy(array $policy): array
    {
        foreach (self::DROPPED_POLICY_KEYS as $key) {
            unset($policy[$key]);
        }

        $policy['IsAdministrator'] = false;
        $policy['IsDisabled'] = false;
        // The device list was the template's own; without it every device is allowed.
        $policy['EnableAllDevices'] = true;

        return $policy;
    }

    /**
     * The configuration (languages, views, playback) holds settings only and is copied as it is.
     *
     * @param  array<string, mixed>  $configuration
     * @return array<string, mixed>
     */
    public static function configuration(array $configuration): array
    {
        return $configuration;
    }

    /**
     * The snapshot of an Emby user (GET /Users/{id}), already sanitised; no tokens or passwords
     * are part of a user object (Emby only reports HasPassword, which is not kept).
     *
     * @param  array<string, mixed>  $user
     * @return array{source_id: string, source_name: string, captured_at: string, policy: array<string, mixed>, configuration: array<string, mixed>}
     */
    public static function snapshot(array $user): array
    {
        if (! isset($user['Policy']) || ! is_array($user['Policy'])) {
            throw ConnectorException::permanent('The Emby template user has no policy (is the API key an admin key?).');
        }

        return [
            'source_id' => (string) ($user['Id'] ?? ''),
            'source_name' => (string) ($user['Name'] ?? ''),
            'captured_at' => now()->toIso8601String(),
            'policy' => self::policy($user['Policy']),
            'configuration' => self::configuration(is_array($user['Configuration'] ?? null) ? $user['Configuration'] : []),
        ];
    }

    /**
     * The stored snapshot of a service, null if none was captured.
     *
     * @return array{source_id: string, source_name: string, captured_at: string, policy: array<string, mixed>, configuration: array<string, mixed>}|null
     */
    public static function stored(Service $service): ?array
    {
        $snapshot = $service->connectorSetting('template_snapshot');

        if (! is_array($snapshot) || ! is_array($snapshot['policy'] ?? null)) {
            return null;
        }

        return [
            'source_id' => (string) ($snapshot['source_id'] ?? ''),
            'source_name' => (string) ($snapshot['source_name'] ?? ''),
            'captured_at' => (string) ($snapshot['captured_at'] ?? ''),
            // Sanitised again: a snapshot from an older version must not bring back the admin flag.
            'policy' => self::policy($snapshot['policy']),
            'configuration' => self::configuration(is_array($snapshot['configuration'] ?? null) ? $snapshot['configuration'] : []),
        ];
    }

    /**
     * What the snapshot holds, for the panel (no ids of users, no secrets).
     *
     * @param  array{source_name: string, captured_at: string, policy: array<string, mixed>, configuration: array<string, mixed>}  $snapshot
     * @return array<string, string>
     */
    public static function summary(array $snapshot): array
    {
        $policy = $snapshot['policy'];
        $configuration = $snapshot['configuration'];
        $folders = array_values(array_filter((array) ($policy['EnabledFolders'] ?? []), fn (mixed $id): bool => is_string($id) || is_int($id)));
        $permissions = array_map(fn (string $label): string => (string) __($label), array_values(array_filter(
            self::PERMISSIONS,
            fn (string $key): bool => (bool) ($policy[$key] ?? false),
            ARRAY_FILTER_USE_KEY,
        )));
        $rating = $policy['MaxParentalRating'] ?? null;
        $blockedTags = array_values(array_filter((array) ($policy['BlockedTags'] ?? []), 'is_string'));
        $streams = (int) ($policy['SimultaneousStreamLimit'] ?? 0);
        // Emby lists the item types (Movie, Series …) whose unrated items are blocked.
        $unrated = $policy['BlockUnratedItems'] ?? [];
        $blocksUnrated = is_array($unrated) ? $unrated !== [] : (bool) $unrated;
        $languages = array_filter([
            'audio' => trim((string) ($configuration['AudioLanguagePreference'] ?? '')),
            'subtitles' => trim((string) ($configuration['SubtitleLanguagePreference'] ?? '')),
        ]);

        return [
            (string) __('Template user') => $snapshot['source_name'] !== '' ? $snapshot['source_name'] : '–',
            (string) __('Captured') => $snapshot['captured_at'] !== '' ? Carbon::parse($snapshot['captured_at'])->isoFormat('LLL') : '–',
            (string) __('Libraries') => (bool) ($policy['EnableAllFolders'] ?? false)
                ? (string) __('All libraries')
                : (string) trans_choice('{0} None|{1} 1 library|[2,*] :count libraries', count($folders), ['count' => count($folders)]),
            (string) __('Permissions') => $permissions === [] ? (string) __('None') : implode(', ', $permissions),
            (string) __('Parental control') => trim(implode(', ', array_filter([
                $rating !== null && $rating !== '' ? (string) __('Max. rating :rating', ['rating' => (string) $rating]) : null,
                $blockedTags !== [] ? (string) __('Blocked tags: :tags', ['tags' => implode(', ', $blockedTags)]) : null,
                $blocksUnrated ? (string) __('Unrated items blocked') : null,
            ]))) ?: (string) __('None'),
            (string) __('Simultaneous streams') => $streams > 0 ? (string) $streams : (string) __('Unlimited'),
            (string) __('Hidden on the login screen') => (bool) ($policy['IsHidden'] ?? false) ? (string) __('Yes') : (string) __('No'),
            (string) __('Language') => $languages === []
                ? (string) __('Server default')
                : implode(', ', array_map(fn (string $kind, string $language): string => (string) __($kind === 'audio' ? 'Audio: :language' : 'Subtitles: :language', ['language' => $language]), array_keys($languages), $languages)),
            (string) __('Admin') => (string) __('Never copied (always off)'),
            (string) __('Not copied') => (string) __('Display preferences and home screen per device, the device list, the password'),
        ];
    }
}
