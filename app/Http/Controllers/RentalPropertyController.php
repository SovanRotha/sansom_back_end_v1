<?php

namespace App\Http\Controllers;

use App\Models\Currency;
use App\Models\FinancialAccount;
use App\Models\RentalProperty;
use App\Models\RentalRoom;
use App\Rules\Own;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RentalPropertyController extends Controller
{
    private const RELATIONS = ['currency', 'utilityCurrency', 'account', 'rooms.currentTenant'];

    /** About 300 KB of picture, plenty for a QR code. */
    private const MAX_QR_LENGTH = 400_000;

    public function index(): JsonResponse
    {
        return response()->json([
            'data' => RentalProperty::query()->with(self::RELATIONS)->orderBy('name')->get()
                ->each(fn (RentalProperty $property): RentalProperty => $this->withReadings($property)),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $property = RentalProperty::query()->create($this->validated($request));

        return response()->json(['data' => $this->withReadings($property->load(self::RELATIONS))], 201);
    }

    public function show(RentalProperty $rentalProperty): JsonResponse
    {
        return response()->json(['data' => $this->withReadings($rentalProperty->load(self::RELATIONS))]);
    }

    public function update(Request $request, RentalProperty $rentalProperty): JsonResponse
    {
        $rentalProperty->update($this->validated($request, true));

        return response()->json(['data' => $this->withReadings($rentalProperty->load(self::RELATIONS))]);
    }

    /** Its rooms, tenants, bills and readings go with it. Rent already received stays in the accounts as income. */
    public function destroy(RentalProperty $rentalProperty): JsonResponse
    {
        $rentalProperty->delete();

        return response()->json(status: 204);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $isUpdate = false): array
    {
        $sometimes = $isUpdate ? ['sometimes'] : [];

        return $request->validate([
            'name' => [...$sometimes, 'required', 'string', 'max:100'],
            'address' => [...$sometimes, 'nullable', 'string', 'max:255'],
            'currency_id' => [...$sometimes, 'required', 'integer', new Own(Currency::class)],
            'account_id' => [...$sometimes, 'nullable', 'integer', new Own(FinancialAccount::class)],
            'utility_currency_id' => [...$sometimes, 'nullable', 'integer', new Own(Currency::class)],
            'electricity_rate' => [...$sometimes, 'nullable', 'numeric', 'min:0'],
            'water_rate' => [...$sometimes, 'nullable', 'numeric', 'min:0'],
            'fees' => [...$sometimes, 'nullable', 'array', 'max:10'],
            'fees.*.name' => ['required', 'string', 'max:50'],
            'fees.*.amount' => ['required', 'numeric', 'min:0'],
            'fees.*.currency_id' => ['required', 'integer', new Own(Currency::class)],
            'due_day' => [...$sometimes, 'integer', 'between:1,28'],
            'reading_day' => [...$sometimes, 'nullable', 'integer', 'between:1,28'],
            'payment_note' => [...$sometimes, 'nullable', 'string', 'max:255'],
            // A small picture of the owner's bank QR, sent as a data URL; the page shrinks it first.
            'payment_qr' => [...$sometimes, 'nullable', 'string', 'max:'.self::MAX_QR_LENGTH, 'regex:/\Adata:image\/(png|jpeg|webp);base64,[A-Za-z0-9+\/=]+\z/'],
            'notes' => [...$sometimes, 'nullable', 'string', 'max:2000'],
        ]);
    }

    /** Each room's last meter readings, the starting point of its next bill. */
    private function withReadings(RentalProperty $property): RentalProperty
    {
        $property->rooms->each(fn (RentalRoom $room): RentalRoom => RentalRoomController::withLastReadings($room));

        return $property;
    }
}
