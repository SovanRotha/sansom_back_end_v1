<?php

namespace App\Http\Controllers;

use App\Services\FinanceAiService;
use App\Services\OpenRouterException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AiInsightController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $insights = $request->user()->aiInsights()
            ->orderByDesc('created_at')
            ->limit(100)
            ->get();

        return response()->json([
            'data' => $insights,
            'meta' => ['unread_count' => $request->user()->aiInsights()->where('is_read', false)->count()],
        ]);
    }

    public function generate(Request $request, FinanceAiService $ai): JsonResponse
    {
        // The completion client can make two bounded OpenRouter attempts (up to
        // 60 seconds each), so avoid PHP's usual 30-second request limit here.
        ini_set('max_execution_time', '130');
        set_time_limit(130);

        try {
            $insights = $ai->generateInsights($request->user());
        } catch (OpenRouterException $exception) {
            return response()->json(['message' => $exception->getMessage()], $exception->status);
        }

        return response()->json(['data' => $insights], 201);
    }

    public function markRead(Request $request, int $insight): JsonResponse
    {
        $record = $request->user()->aiInsights()->findOrFail($insight);
        $record->update(['is_read' => true]);

        return response()->json(['data' => $record->refresh()]);
    }

    public function destroy(Request $request, int $insight): JsonResponse
    {
        $record = $request->user()->aiInsights()->findOrFail($insight);
        $record->delete();

        return response()->json(status: 204);
    }
}
