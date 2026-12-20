<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\AdminStatistics;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OverviewController extends Controller
{
    public function show(Request $request, AdminStatistics $statistics): JsonResponse
    {
        $validated = $request->validate(['days' => ['sometimes', 'integer', Rule::in([7, 30, 90])]]);

        return response()->json(['data' => $statistics->forLastDays((int) ($validated['days'] ?? 30))]);
    }
}
