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
                && Schema::hasTable('cache_locks') && Schema::hasTable('jobs') && Schema::hasTable('failed_jobs');
        } catch (Throwable) {
            $ready = false;
        }
        return response()->json(['status' => $ready ? 'ready' : 'unavailable', 'gameplay' => 'disabled'], $ready ? 200 : 503);
    }
}
