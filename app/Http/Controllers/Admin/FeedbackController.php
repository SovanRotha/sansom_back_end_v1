<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\UserFeedback;
use App\Services\NotificationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Feedback is written for the Sansom team, so admins read it in full.
 */
class FeedbackController extends Controller
{
    /** @var array<string, string> What the person is told when their feedback moves to a status. */
    private const array UPDATES = [
        'reviewing' => 'The Sansom team is looking at your feedback “%s”.',
        'resolved' => 'Your feedback “%s” has been resolved. Thank you for helping improve Sansom.',
        'closed' => 'Your feedback “%s” has been closed. Thank you for sending it.',
    ];

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['sometimes', 'nullable', Rule::in(UserFeedback::STATUSES)],
            'type' => ['sometimes', 'nullable', Rule::in(UserFeedback::TYPES)],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);
        $search = strtolower(trim($validated['search'] ?? ''));

        $feedback = UserFeedback::query()
            ->with('user:id,name,email')
            ->when($validated['status'] ?? null, fn (Builder $query, string $status): Builder => $query->where('status', $status))
            ->when($validated['type'] ?? null, fn (Builder $query, string $type): Builder => $query->where('type', $type))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $pattern = '%'.addcslashes($search, '%_\\').'%';
                $query->where(fn (Builder $match): Builder => $match
                    ->whereRaw("lower(subject) like ? escape '\\'", [$pattern])
                    ->orWhereHas('user', fn (Builder $user): Builder => $user->whereRaw("lower(email) like ? escape '\\'", [$pattern])));
            })
            ->latest('created_at')
            ->latest('id')
            ->paginate(20);

        $counts = UserFeedback::query()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return response()->json([
            'data' => collect($feedback->items())->map(fn (UserFeedback $item): array => $this->present($item))->all(),
            'meta' => [
                'current_page' => $feedback->currentPage(),
                'last_page' => $feedback->lastPage(),
                'total' => $feedback->total(),
                'counts' => collect(UserFeedback::STATUSES)->mapWithKeys(fn (string $status): array => [$status => (int) ($counts[$status] ?? 0)])->all(),
            ],
        ]);
    }

    public function update(Request $request, int $feedback, NotificationService $notifications): JsonResponse
    {
        $validated = $request->validate(['status' => ['required', Rule::in(UserFeedback::STATUSES)]]);
        $item = UserFeedback::query()->with('user:id,name,email')->findOrFail($feedback);

        if ($item->status !== $validated['status']) {
            $item->forceFill(['status' => $validated['status']])->save();

            if (isset(self::UPDATES[$item->status])) {
                $notifications->send(
                    (int) $item->user_id,
                    'feedback',
                    'Feedback '.$item->status,
                    sprintf(self::UPDATES[$item->status], $item->subject),
                    ['feedback_id' => $item->id, 'status' => $item->status],
                    null,
                    'feedback:'.$item->id.':'.$item->status,
                );
            }
        }

        return response()->json(['data' => $this->present($item)]);
    }

    /** @return array<string, mixed> */
    private function present(UserFeedback $item): array
    {
        return [
            'id' => $item->id,
            'type' => $item->type,
            'subject' => $item->subject,
            'message' => $item->message,
            'status' => $item->status,
            'created_at' => $item->created_at,
            'user' => $item->user === null ? null : ['id' => $item->user->id, 'name' => $item->user->name, 'email' => $item->user->email],
        ];
    }
}
