<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Services\ActivityLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The security log: sign-ins with their place and device, and what kind of changes were made. */
class ActivityController extends Controller
{
    public const KINDS = ['all', 'sign_ins', 'failed', 'changes', 'admin'];

    public function index(Request $request, ActivityLogger $logger): JsonResponse
    {
        $validated = $request->validate([
            'kind' => ['sometimes', 'nullable', Rule::in(self::KINDS)],
            'user_id' => ['sometimes', 'nullable', 'integer'],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);
        $search = strtolower(trim($validated['search'] ?? ''));

        $entries = ActivityLog::query()
            ->with('user:id,name,email')
            ->when(isset($validated['user_id']), fn (Builder $query): Builder => $query->where('user_id', $validated['user_id']))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $pattern = '%'.addcslashes($search, '%_\\').'%';
                $query->where(fn (Builder $match): Builder => $match
                    ->whereRaw("lower(email) like ? escape '\\'", [$pattern])
                    ->orWhere('ip_address', 'like', addcslashes($search, '%_\\').'%'));
            })
            ->tap(fn (Builder $query) => $this->ofKind($query, $validated['kind'] ?? 'all'))
            ->latest('created_at')
            ->latest('id')
            ->paginate(20);

        $since = now()->subDay();

        return response()->json([
            'data' => collect($entries->items())->map(fn (ActivityLog $entry): array => $this->present($entry, $logger))->all(),
            'meta' => [
                'current_page' => $entries->currentPage(),
                'last_page' => $entries->lastPage(),
                'total' => $entries->total(),
                'last_day' => [
                    'sign_ins' => ActivityLog::query()->where('action', 'login')->where('created_at', '>=', $since)->count(),
                    'failed_sign_ins' => ActivityLog::query()->whereIn('action', ActivityLog::FAILED_SIGN_INS)->where('created_at', '>=', $since)->count(),
                    'addresses' => ActivityLog::query()->where('action', 'login')->where('created_at', '>=', $since)->distinct()->count('ip_address'),
                ],
            ],
        ]);
    }

    /** @param  Builder<ActivityLog>  $query */
    private function ofKind(Builder $query, string $kind): void
    {
        match ($kind) {
            'sign_ins' => $query->whereIn('action', ['login', 'register', 'logout']),
            'failed' => $query->where(fn (Builder $failed): Builder => $failed
                ->whereIn('action', ActivityLog::FAILED_SIGN_INS)
                ->orWhere('status', '>=', 400)),
            'changes' => $query->whereNotIn('action', ActivityLog::SIGN_IN_ACTIONS)->where(fn (Builder $own): Builder => $this->notAdmin($own)),
            'admin' => $query->where(fn (Builder $admin): Builder => $admin->where('action', 'like', 'admin.%')->orWhere('action', 'like', '% admin/%')),
            default => null,
        };
    }

    /**
     * @param  Builder<ActivityLog>  $query
     * @return Builder<ActivityLog>
     */
    private function notAdmin(Builder $query): Builder
    {
        return $query->where('action', 'not like', 'admin.%')->where('action', 'not like', '% admin/%');
    }

    /** @return array<string, mixed> */
    private function present(ActivityLog $entry, ActivityLogger $logger): array
    {
        $isAdmin = str_starts_with($entry->action, 'admin.') || str_contains($entry->action, ' admin/');

        return [
            'id' => $entry->id,
            'created_at' => $entry->created_at,
            'label' => $entry->label(),
            'action' => $entry->action,
            'kind' => match (true) {
                in_array($entry->action, ActivityLog::FAILED_SIGN_INS, true) || ($entry->status ?? 0) >= 400 => 'failed',
                in_array($entry->action, ActivityLog::SIGN_IN_ACTIONS, true) => 'sign_in',
                $isAdmin => 'admin',
                default => 'change',
            },
            'status' => $entry->status,
            'person' => $entry->user === null ? null : ['id' => $entry->user->id, 'name' => $entry->user->name, 'email' => $entry->user->email],
            'email' => $entry->email,
            'record_type' => $entry->record_type,
            'record_id' => $entry->record_id,
            'fields' => $entry->fields ?? [],
            'ip_address' => $entry->ip_address,
            'device' => [
                'type' => $entry->device_type,
                'name' => $entry->device_name,
                'os' => $entry->os,
                'browser' => $entry->browser,
                'text' => $logger->deviceText($entry),
            ],
        ];
    }
}
