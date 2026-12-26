<?php

namespace App\Modules\Rota;

use App\Http\Controllers\Controller;
use App\Models\Staff;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;

/**
 * The staff app's own rota.
 */
class RotaAppController extends Controller
{
    public function index(#[CurrentUser('staff')] Staff $staff, RotaService $rotaService): JsonResponse
    {
        return response()->json([
            'today' => today()->toDateString(),
            'weeks' => $rotaService->calendar($staff),
        ]);
    }
}
