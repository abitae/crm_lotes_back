<?php

namespace App\Services\Inmopro;

use Illuminate\Support\Facades\DB;

class ClientInteractionBackfill
{
    /**
     * Fill clients.last_interaction_at only when it is empty:
     * the latest CRM event, or the client creation date when there are none.
     */
    public static function run(): void
    {
        DB::table('clients')
            ->select(['id', 'created_at'])
            ->whereNull('last_interaction_at')
            ->orderBy('id')
            ->chunkById(500, function ($clients): void {
                $ids = [];
                foreach ($clients as $client) {
                    $ids[] = $client->id;
                }

                $lastByClient = DB::table('client_crm_events')
                    ->whereIn('client_id', $ids)
                    ->groupBy('client_id')
                    ->selectRaw('client_id, MAX(created_at) as last_at')
                    ->pluck('last_at', 'client_id');

                foreach ($clients as $client) {
                    $last = $lastByClient[$client->id] ?? $lastByClient[(string) $client->id] ?? $client->created_at;

                    DB::table('clients')->where('id', $client->id)->update([
                        'last_interaction_at' => $last,
                    ]);
                }
            });
    }
}
