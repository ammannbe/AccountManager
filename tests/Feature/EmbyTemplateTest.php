<?php

namespace Tests\Feature;

use App\Connectors\ConnectorException;
use App\Connectors\Emby\EmbyTemplate;
use App\Models\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Sanitising the Emby template user (App\Connectors\Emby\EmbyTemplate).
 */
class EmbyTemplateTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A template user as GET /Users/{id} returns it (fields of Emby 4.8).
     *
     * @param  array<string, mixed>  $policy
     * @param  array<string, mixed>  $configuration
     * @return array<string, mixed>
     */
    public static function templateUser(array $policy = [], array $configuration = []): array
    {
        return [
            'Name' => '0_VORLAGE',
            'Id' => 'f00d0000000000000000000000000001',
            'ServerId' => 'server-1',
            'HasPassword' => true,
            'HasConfiguredPassword' => true,
            'LastLoginDate' => null,
            'Policy' => $policy + [
                'IsAdministrator' => true,
                'IsHidden' => true,
                'IsHiddenRemotely' => true,
                'IsDisabled' => true,
                'MaxParentalRating' => 12,
                'BlockedTags' => ['horror'],
                'BlockUnratedItems' => ['Movie'],
                'EnableUserPreferenceAccess' => true,
                'EnableRemoteAccess' => true,
                'EnableMediaPlayback' => true,
                'EnableContentDownloading' => false,
                'EnableLiveTvAccess' => true,
                'EnableContentDeletion' => false,
                'EnableAllFolders' => false,
                'EnabledFolders' => ['3a1b', '7c2d'],
                'EnableAllDevices' => false,
                'EnabledDevices' => ['device-of-the-template'],
                'InvalidLoginAttemptCount' => 3,
                'AuthenticationProviderId' => 'Emby.Server.Implementations.Library.DefaultAuthenticationProvider',
                'PasswordResetProviderId' => 'Emby.Server.Implementations.Library.DefaultPasswordResetProvider',
                'IsLockedOut' => true,
                'SimultaneousStreamLimit' => 2,
            ],
            'Configuration' => $configuration + [
                'AudioLanguagePreference' => 'ger',
                'SubtitleLanguagePreference' => 'ger',
                'PlayDefaultAudioTrack' => true,
                'SubtitleMode' => 'Smart',
                'OrderedViews' => ['3a1b', '7c2d'],
                'EnableNextEpisodeAutoPlay' => true,
            ],
        ];
    }

    public function test_the_admin_flag_and_the_disabled_flag_are_never_copied(): void
    {
        $policy = EmbyTemplate::policy(self::templateUser()['Policy']);

        $this->assertFalse($policy['IsAdministrator']);
        $this->assertFalse($policy['IsDisabled']);
    }

    public function test_fields_of_the_template_user_itself_are_dropped(): void
    {
        $policy = EmbyTemplate::policy(self::templateUser()['Policy']);

        foreach (EmbyTemplate::DROPPED_POLICY_KEYS as $key) {
            $this->assertArrayNotHasKey($key, $policy);
        }

        // The template's own device list is dropped, so every device may log in.
        $this->assertTrue($policy['EnableAllDevices']);
    }

    public function test_libraries_permissions_parental_control_and_languages_are_copied_as_they_are(): void
    {
        $user = self::templateUser();
        $snapshot = EmbyTemplate::snapshot($user);

        $this->assertFalse($snapshot['policy']['EnableAllFolders']);
        $this->assertSame(['3a1b', '7c2d'], $snapshot['policy']['EnabledFolders']);
        $this->assertSame(12, $snapshot['policy']['MaxParentalRating']);
        $this->assertSame(['horror'], $snapshot['policy']['BlockedTags']);
        $this->assertSame(['Movie'], $snapshot['policy']['BlockUnratedItems']);
        $this->assertTrue($snapshot['policy']['IsHidden']);
        $this->assertTrue($snapshot['policy']['EnableLiveTvAccess']);
        $this->assertFalse($snapshot['policy']['EnableContentDownloading']);
        $this->assertSame(2, $snapshot['policy']['SimultaneousStreamLimit']);
        $this->assertSame($user['Configuration'], $snapshot['configuration']);
        $this->assertSame('0_VORLAGE', $snapshot['source_name']);
        $this->assertSame('f00d0000000000000000000000000001', $snapshot['source_id']);
    }

    public function test_a_snapshot_holds_no_password_state_or_other_user_fields(): void
    {
        $snapshot = EmbyTemplate::snapshot(self::templateUser());

        $this->assertSame(['source_id', 'source_name', 'captured_at', 'policy', 'configuration'], array_keys($snapshot));
        $encoded = (string) json_encode($snapshot);
        $this->assertStringNotContainsString('HasPassword', $encoded);
        $this->assertStringNotContainsString('server-1', $encoded);
        $this->assertStringNotContainsString('device-of-the-template', $encoded);
    }

    public function test_a_user_without_a_policy_cannot_be_a_template(): void
    {
        $this->expectException(ConnectorException::class);

        EmbyTemplate::snapshot(['Name' => 'x', 'Id' => '1']);
    }

    public function test_a_stored_snapshot_is_sanitised_again(): void
    {
        $service = Service::factory()->create(['connector' => 'emby', 'connector_config' => ['template_snapshot' => [
            'source_name' => 'old',
            'policy' => ['IsAdministrator' => true, 'IsDisabled' => true, 'EnableAllFolders' => true, 'AuthenticationProviderId' => 'x'],
            'configuration' => 'not an array',
        ]]]);

        $snapshot = EmbyTemplate::stored($service);

        $this->assertNotNull($snapshot);
        $this->assertFalse($snapshot['policy']['IsAdministrator']);
        $this->assertFalse($snapshot['policy']['IsDisabled']);
        $this->assertArrayNotHasKey('AuthenticationProviderId', $snapshot['policy']);
        $this->assertSame([], $snapshot['configuration']);

        $service->update(['connector_config' => ['template_snapshot' => 'garbage']]);
        $this->assertNull(EmbyTemplate::stored($service->refresh()));
    }

    public function test_the_summary_lists_what_was_captured_without_ids(): void
    {
        $summary = EmbyTemplate::summary(EmbyTemplate::snapshot(self::templateUser()));

        $this->assertSame('0_VORLAGE', $summary['Template user']);
        $this->assertSame('2 libraries', $summary['Libraries']);
        $this->assertStringContainsString('Live TV', $summary['Permissions']);
        $this->assertStringNotContainsString('Downloads', $summary['Permissions']);
        $this->assertStringContainsString('Max. rating 12', $summary['Parental control']);
        $this->assertStringContainsString('horror', $summary['Parental control']);
        $this->assertStringContainsString('Unrated items blocked', $summary['Parental control']);
        $this->assertSame('Audio: ger, Subtitles: ger', $summary['Language']);
        $this->assertSame('Never copied (always off)', $summary['Admin']);
        $this->assertStringNotContainsString('f00d', implode(' ', $summary));

        $all = EmbyTemplate::summary(EmbyTemplate::snapshot(self::templateUser(['EnableAllFolders' => true, 'MaxParentalRating' => null, 'BlockedTags' => [], 'BlockUnratedItems' => []])));
        $this->assertSame('All libraries', $all['Libraries']);
        $this->assertSame('None', $all['Parental control']);
    }
}
