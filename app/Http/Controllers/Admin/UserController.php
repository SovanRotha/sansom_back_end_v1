<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Currency;
use App\Models\User;
use App\Services\ActivityLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Admins see how much a person uses Sansom, never their amounts or chats.
 */
class UserController extends Controller
{
    private const array COUNTS = ['transactions', 'budgets', 'goals', 'billReminders', 'transactionImports', 'aiConversations'];

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'status' => ['sometimes', 'nullable', Rule::in(['active', 'blocked', 'admin'])],
        ]);
        $search = strtolower(trim($validated['search'] ?? ''));

        $users = $this->query()
            ->when($search !== '', function (Builder $query) use ($search): void {
                $pattern = '%'.addcslashes($search, '%_\\').'%';
                $query->where(fn (Builder $match): Builder => $match
                    ->whereRaw("lower(name) like ? escape '\\'", [$pattern])
                    ->orWhereRaw("lower(email) like ? escape '\\'", [$pattern]));
            })
            ->when(($validated['status'] ?? null) === 'active', fn (Builder $query): Builder => $query->whereNull('blocked_at'))
            ->when(($validated['status'] ?? null) === 'blocked', fn (Builder $query): Builder => $query->whereNotNull('blocked_at'))
            ->when(($validated['status'] ?? null) === 'admin', fn (Builder $query): Builder => $query->where('is_admin', true))
            ->latest('id')
            ->paginate(10);

        return response()->json([
            'data' => collect($users->items())->map(fn (User $user): array => $this->present($user))->all(),
            'meta' => [
                'current_page' => $users->currentPage(),
                'last_page' => $users->lastPage(),
                'total' => $users->total(),
            ],
        ]);
    }

    public function show(int $user): JsonResponse
    {
        return $this->respond($user);
    }

    public function update(Request $request, User $user): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'email' => ['sometimes', 'required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user)],
            'is_admin' => ['sometimes', 'required', 'boolean'],
            'is_blocked' => ['sometimes', 'required', 'boolean'],
        ]);
        $isAdmin = (bool) ($validated['is_admin'] ?? $user->is_admin);
        $isBlocked = (bool) ($validated['is_blocked'] ?? $user->isBlocked());

        if ($user->is($request->user()) && (! $isAdmin || $isBlocked)) {
            throw ValidationException::withMessages(['user' => ['You can’t block yourself or remove your own admin access.']]);
        }
        if ($isAdmin && $isBlocked) {
            throw ValidationException::withMessages(['user' => ['Remove admin access before blocking this person.']]);
        }

        $user->fill(collect($validated)->only(['name', 'email'])->all());
        $user->forceFill([
            'is_admin' => $isAdmin,
            'blocked_at' => $isBlocked ? ($user->blocked_at ?? now()) : null,
        ])->save();
        if ($isBlocked) {
            $user->tokens()->delete();
        }

        return $this->respond($user->id);
    }

    public function updatePassword(Request $request, User $user): JsonResponse
    {
        $validated = $request->validate(['password' => ['required', 'string', 'min:8']]);

        $user->update($validated);
        // Whoever was signed in with the old password has to sign in again.
        $user->tokens()
            ->when($user->is($request->user()), fn (Builder $query): Builder => $query->whereKeyNot($request->user()->currentAccessToken()->getKey()))
            ->delete();

        return response()->json(['message' => 'The password has been changed.']);
    }

    public function destroy(Request $request, User $user): JsonResponse
    {
        if ($user->isAdmin()) {
            throw ValidationException::withMessages(['user' => ['An admin can’t be deleted. Remove admin access first.']]);
        }

        $avatar = $user->profile?->avatar;
        // Their records use these currencies, so the currencies go after the records.
        $currencies = Currency::query()->where('user_id', $user->id)->pluck('id');
        $user->tokens()->delete();
        $user->delete();
        Currency::query()->whereKey($currencies)->delete();
        if ($avatar && str_starts_with($avatar, 'user-avatars/')) {
            Storage::disk('public')->delete($avatar);
        }

        return response()->json(status: 204);
    }

    /** @return Builder<User> */
    private function query(): Builder
    {
        return User::query()
            ->with(['profile', 'notificationPreference', 'latestSignIn'])
            ->withCount(self::COUNTS)
            ->withMax('tokens', 'last_used_at');
    }

    private function respond(int $userId): JsonResponse
    {
        return response()->json(['data' => $this->present($this->query()->findOrFail($userId))]);
    }

    /** @return array<string, mixed> */
    private function present(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'avatar' => $user->profile?->avatar,
            'is_admin' => $user->isAdmin(),
            'is_blocked' => $user->isBlocked(),
            'created_at' => $user->created_at,
            'last_active_at' => $user->tokens_max_last_used_at ? Carbon::parse($user->tokens_max_last_used_at)->toJSON() : null,
            'telegram_connected' => (bool) $user->notificationPreference?->hasPrivateTelegramChat(),
            'last_sign_in' => $user->latestSignIn === null ? null : [
                'at' => $user->latestSignIn->created_at,
                'ip_address' => $user->latestSignIn->ip_address,
                'device_type' => $user->latestSignIn->device_type,
                'device' => app(ActivityLogger::class)->deviceText($user->latestSignIn),
            ],
            'counts' => [
                'transactions' => $user->transactions_count,
                'budgets' => $user->budgets_count,
                'goals' => $user->goals_count,
                'bills' => $user->bill_reminders_count,
                'imports' => $user->transaction_imports_count,
                'ai_conversations' => $user->ai_conversations_count,
            ],
        ];
    }
}
