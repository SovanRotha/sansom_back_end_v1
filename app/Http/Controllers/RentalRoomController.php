<?php

namespace App\Http\Controllers;

use App\Models\RentalMeterReading;
use App\Models\RentalProperty;
use App\Models\RentalRoom;
use App\Rules\Own;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RentalRoomController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'data' => RentalRoom::query()->with(['property', 'currentTenant'])->orderBy('name')->get()
                ->each(fn (RentalRoom $room): RentalRoom => self::withLastReadings($room)),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'property_id' => ['required', 'integer', new Own(RentalProperty::class)],
            ...$this->rules(),
        ]);
        $room = RentalRoom::query()->create($validated);

        return response()->json(['data' => self::withLastReadings($room->load(['property', 'currentTenant']))], 201);
    }

    public function show(RentalRoom $rentalRoom): JsonResponse
    {
        return response()->json(['data' => self::withLastReadings($rentalRoom->load(['property', 'currentTenant', 'tenants']))]);
    }

    public function update(Request $request, RentalRoom $rentalRoom): JsonResponse
    {
        $rentalRoom->update($request->validate($this->rules(true)));

        return response()->json(['data' => self::withLastReadings($rentalRoom->load(['property', 'currentTenant']))]);
    }

    public function destroy(RentalRoom $rentalRoom): JsonResponse
    {
        $rentalRoom->delete();

        return response()->json(status: 204);
    }

    /** @return array<string, list<mixed>> */
    private function rules(bool $isUpdate = false): array
    {
        $sometimes = $isUpdate ? ['sometimes'] : [];

        return [
            'name' => [...$sometimes, 'required', 'string', 'max:50'],
            'rent_amount' => [...$sometimes, 'required', 'numeric', 'min:0'],
            'electricity_rate' => [...$sometimes, 'nullable', 'numeric', 'min:0'],
            'water_rate' => [...$sometimes, 'nullable', 'numeric', 'min:0'],
            'notes' => [...$sometimes, 'nullable', 'string', 'max:2000'],
        ];
    }

    public static function withLastReadings(RentalRoom $room): RentalRoom
    {
        $last = [];
        foreach (RentalMeterReading::METERS as $meter) {
            $reading = $room->meterReadings()->where('meter', $meter)->orderByDesc('read_on')->orderByDesc('id')->first(['reading', 'read_on']);
            $last[$meter] = $reading === null ? null : ['reading' => (float) $reading->reading, 'read_on' => $reading->read_on->toDateString()];
        }

        return $room->forceFill(['last_readings' => $last]);
    }
}
