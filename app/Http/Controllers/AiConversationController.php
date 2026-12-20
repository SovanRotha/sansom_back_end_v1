<?php

namespace App\Http\Controllers;

use App\Models\AiConversation;
use App\Services\FinanceAiService;
use App\Services\OpenRouterException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AiConversationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $request->user()->aiConversations()
                ->with('latestMessage')
                ->withCount('messages')
                ->orderByDesc('updated_at')
                ->limit(100)
                ->get(),
        ]);
    }

    public function show(Request $request, int $conversation): JsonResponse
    {
        $record = $request->user()->aiConversations()->with('messages')->findOrFail($conversation);

        return response()->json(['data' => $record]);
    }

    public function sendMessage(Request $request, FinanceAiService $ai): JsonResponse
    {
        $validated = $request->validate([
            'conversation_id' => ['nullable', 'integer'],
            'content' => ['required', 'string', 'max:6000'],
        ]);

        $user = $request->user();
        $isNewConversation = blank($validated['conversation_id'] ?? null);
        $conversation = $isNewConversation
            ? $user->aiConversations()->create(['title' => Str::limit(trim($validated['content']), 72)])
            : $user->aiConversations()->findOrFail($validated['conversation_id']);

        try {
            $reply = $ai->answer($user, $conversation, trim($validated['content']));
        } catch (OpenRouterException $exception) {
            if ($isNewConversation) {
                $conversation->delete();
            }

            return response()->json(['message' => $exception->getMessage()], $exception->status);
        }

        [$userMessage, $assistantMessage] = DB::transaction(function () use ($conversation, $validated, $reply) {
            $userMessage = $conversation->messages()->create([
                'role' => 'user',
                'content' => trim($validated['content']),
                'created_at' => now(),
            ]);
            $assistantMessage = $conversation->messages()->create([
                'role' => 'assistant',
                'content' => $reply,
                'created_at' => now(),
            ]);
            $conversation->touch();

            return [$userMessage, $assistantMessage];
        });

        return response()->json([
            'data' => [
                'conversation' => $conversation->refresh()->load('latestMessage')->loadCount('messages'),
                'user_message' => $userMessage,
                'assistant_message' => $assistantMessage,
            ],
        ], 201);
    }

    public function destroy(Request $request, int $conversation): JsonResponse
    {
        $record = $request->user()->aiConversations()->findOrFail($conversation);
        $record->delete();

        return response()->json(status: 204);
    }
}
