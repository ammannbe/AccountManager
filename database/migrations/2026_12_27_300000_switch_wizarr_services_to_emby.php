<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Wizarr was replaced by the Emby connector (docs/emby.md): services of the connector "wizarr"
 * switch to "emby" and keep only the settings that still apply (suspend_linked_users); the Wizarr
 * URL, key, server and invitation settings go. The Emby URL and API key are entered in the service
 * form afterwards; connectors:adopt-wizarr then links the existing accounts with their Emby users.
 * Pending runs of the Wizarr connector are skipped (there is no Wizarr connector anymore).
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('services')->where('connector', 'wizarr')->get(['id', 'connector_config']) as $service) {
            $config = $service->connector_config !== null ? json_decode(Crypt::decryptString($service->connector_config), true) : [];
            $kept = array_intersect_key(is_array($config) ? $config : [], array_flip(['suspend_linked_users']));

            DB::table('services')->where('id', $service->id)->update([
                'connector' => 'emby',
                'connector_config' => $kept === [] ? null : Crypt::encryptString((string) json_encode($kept)),
                'updated_at' => now(),
            ]);
        }

        DB::table('connector_runs')
            ->where('connector', 'wizarr')
            ->where('status', 'pending')
            ->update(['status' => 'skipped', 'message' => 'Wizarr was replaced by the Emby connector.', 'finished_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        // The Wizarr settings are gone; switching back needs them entered again by hand.
    }
};
