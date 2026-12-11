<?php
declare(strict_types=1);
namespace App\Http\Controllers;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;
final class ReadinessController
{
    public function __invoke(): JsonResponse
    {
        try {
            DB::connection()->getPdo();
            $ready = Schema::hasTable('sessions') && Schema::hasTable('cache')
                && Schema::hasTable('cache_locks') && Schema::hasTable('jobs') && Schema::hasTable('failed_jobs')
                && Schema::hasTable('accounts') && Schema::hasTable('account_sessions') && Schema::hasTable('account_login_buckets')
                && Schema::hasTable('rulesets') && Schema::hasTable('rule_approvals')
                && Schema::hasTable('rounds') && Schema::hasTable('round_registrations')
                && Schema::hasTable('empires') && Schema::hasTable('empire_inventory')
                && Schema::hasTable('empire_events') && Schema::hasTable('empire_asset_deltas')
                && Schema::hasTable('synthetic_login_events') && Schema::hasTable('empire_reward_receipts') && Schema::hasTable('empire_scout_receipts') && Schema::hasTable('empire_income_receipts') && Schema::hasTable('empire_production_receipts') && Schema::hasTable('empire_consumption_receipts') && Schema::hasTable('empire_departure_receipts') && Schema::hasTable('empire_purchase_receipts') && Schema::hasTable('empire_sale_receipts') && Schema::hasTable('synthetic_encounters') && Schema::hasTable('empire_skirmish_receipts') && Schema::hasColumns('empire_skirmish_receipts',['participation_version','participation_payload']);
        } catch (Throwable) {
            $ready = false;
        }
        return response()->json(['status' => $ready ? 'ready' : 'unavailable', 'gameplay' => 'disabled'], $ready ? 200 : 503);
    }
}
