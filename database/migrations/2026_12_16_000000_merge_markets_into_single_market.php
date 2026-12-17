<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        $markets = DB::table('markets')
            ->orderByRaw('CASE WHEN deleted_at IS NULL THEN 0 ELSE 1 END')
            ->orderBy('id')
            ->get();
        if ($markets->count() <= 1) {
            return;
        }

        $primaryMarketId = (int) $markets->first()->id;
        $visitCount = (int) DB::table('markets')->sum('visit_count');

        foreach ($markets->skip(1) as $market) {
            $sourceMarketId = (int) $market->id;
            $prefix = strtoupper(substr(Str::slug($market->slug ?: 'marche-'.$sourceMarketId), 0, 24));

            // Prefix labels before changing market_id to preserve the existing unique keys.
            DB::table('market_blocks')
                ->where('market_id', $sourceMarketId)
                ->orderBy('id')
                ->get(['id', 'name'])
                ->each(function ($block) use ($prefix): void {
                    DB::table('market_blocks')->where('id', $block->id)->update([
                        'name' => substr($prefix.' - '.$block->name, 0, 255),
                    ]);
                });

            DB::table('places')
                ->where('market_id', $sourceMarketId)
                ->orderBy('id')
                ->get(['id', 'number'])
                ->each(function ($place) use ($prefix): void {
                    DB::table('places')->where('id', $place->id)->update([
                        'number' => substr($prefix.'-'.$place->number, 0, 255),
                    ]);
                });

            foreach (['market_blocks', 'places', 'place_requests', 'payment_receipts', 'payment_methods', 'market_activities'] as $table) {
                if (DB::getSchemaBuilder()->hasTable($table)) {
                    DB::table($table)->where('market_id', $sourceMarketId)->update([
                        'market_id' => $primaryMarketId,
                    ]);
                }
            }

            DB::table('users')->where('managed_market_id', $sourceMarketId)->update([
                'managed_market_id' => $primaryMarketId,
            ]);

            DB::table('markets')->where('id', $sourceMarketId)->delete();
        }

        $totalPlaces = DB::table('places')
            ->where('market_id', $primaryMarketId)
            ->whereNull('deleted_at')
            ->count();
        $occupiedPlaces = DB::table('places')
            ->where('market_id', $primaryMarketId)
            ->whereNull('deleted_at')
            ->whereIn('status', ['occupied', 'reserved'])
            ->count();

        DB::table('markets')->where('id', $primaryMarketId)->update([
            'total_places' => $totalPlaces,
            'occupied_places' => $occupiedPlaces,
            'visit_count' => $visitCount,
            'deleted_at' => null,
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        throw new RuntimeException('La fusion des marchés ne peut pas être annulée automatiquement.');
    }
};
