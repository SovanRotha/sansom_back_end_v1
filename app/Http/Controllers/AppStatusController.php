<?php

namespace App\Http\Controllers;

use App\Services\AppControls;
use Illuminate\Http\JsonResponse;

class AppStatusController extends Controller
{
    public function show(AppControls $controls): JsonResponse
    {
        return response()->json(['data' => $controls->all()]);
    }
}
