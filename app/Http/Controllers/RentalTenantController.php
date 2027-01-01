<?php

namespace App\Http\Controllers;

use App\Models\RentalRoom;
use App\Models\RentalTenant;
use App\Rules\Own;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class RentalTenantController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => RentalTenant::query()->with('room.property')->orderByDesc('move_in_date')->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'room_id' => ['required', 'integer', new Own(RentalRoom::class)],
            ...$this->rules(),
        ]);
        $tenant = new RentalTenant($validated);
        $this->refuseOverlap($tenant);
        $tenant->save();

        return response()->json(['data' => $tenant->load('room.property')], 201);
    }

    public function show(RentalTenant $rentalTenant): JsonResponse
    {
        return response()->json(['data' => $rentalTenant->load('room.property')]);
    }

    public function update(Request $request, RentalTenant $rentalTenant): JsonResponse
    {
        $rentalTenant->fill($request->validate($this->rules(true)));
        if ($rentalTenant->move_out_date !== null && $rentalTenant->move_out_date->lt($rentalTenant->move_in_date)) {
            throw ValidationException::withMessages(['move_out_date' => ['The move-out date must be on or after the move-in date.']]);
        }
        $this->refuseOverlap($rentalTenant);
        $rentalTenant->save();

        return response()->json(['data' => $rentalTenant->load('room.property')]);
    }

    /** Their bills stay, without a tenant's name. */
    public function destroy(RentalTenant $rentalTenant): JsonResponse
    {
        $rentalTenant->delete();

        return response()->json(status: 204);
    }

    /** @return array<string, list<mixed>> */
    private function rules(bool $isUpdate = false): array
    {
        $sometimes = $isUpdate ? ['sometimes'] : [];

        return [
            'name' => [...$sometimes, 'required', 'string', 'max:100'],
            'phone' => [...$sometimes, 'nullable', 'string', 'max:30'],
            'move_in_date' => [...$sometimes, 'required', 'date'],
            'contract_end_date' => [...$sometimes, 'nullable', 'date'],
            'move_out_date' => [...$sometimes, 'nullable', 'date', ...($isUpdate ? [] : ['after_or_equal:move_in_date'])],
            'deposit_amount' => [...$sometimes, 'numeric', 'min:0'],
            'notes' => [...$sometimes, 'nullable', 'string', 'max:2000'],
        ];
    }

    /** A room has one tenant at a time. */
    private function refuseOverlap(RentalTenant $tenant): void
    {
        $other = RentalTenant::query()
            ->where('room_id', $tenant->room_id)
            ->when($tenant->exists, fn ($query) => $query->whereKeyNot($tenant->id))
            ->when($tenant->move_out_date !== null, fn ($query) => $query->whereDate('move_in_date', '<', $tenant->move_out_date))
            ->where(fn ($query) => $query->whereNull('move_out_date')->orWhereDate('move_out_date', '>', $tenant->move_in_date))
            ->first();

        if ($other !== null) {
            throw ValidationException::withMessages([
                'move_in_date' => ["{$other->name} lives in this room then. Set their move-out date first."],
            ]);
        }
    }
}
