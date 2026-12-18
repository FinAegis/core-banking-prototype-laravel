<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Monitoring\Operations\CheckStatus;
use App\Domain\Monitoring\Operations\OperationsCheck;
use App\Domain\Monitoring\Operations\OperationsStatus;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/v1/ops/health, asked by the external monitor every few minutes.
 * It answers only with the secret OPS_HEALTH_TOKEN in the X-Ops-Token
 * header, and looks like a missing page otherwise. A failed check answers
 * 503, so the monitor alerts; warnings answer 200 and show on the admin
 * Operations page.
 */
final class OpsHealthController extends Controller
{
    public function __invoke(Request $request, OperationsStatus $status): JsonResponse
    {
        $token = (string) config('operations.health_token', '');
        $given = (string) $request->header('X-Ops-Token', '');

        if ($token === '' || $given === '' || ! hash_equals($token, $given)) {
            abort(404);
        }

        $checks = $status->checks();
        $overall = OperationsStatus::overall($checks);

        return response()->json([
            'status'     => $overall->value,
            'checked_at' => now()->toIso8601String(),
            'checks'     => array_map(fn (OperationsCheck $check) => $check->toArray(), $checks),
        ], $overall === CheckStatus::Fail ? 503 : 200, ['Cache-Control' => 'no-store, private']);
    }
}
