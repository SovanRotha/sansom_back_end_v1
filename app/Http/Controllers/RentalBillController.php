<?php

namespace App\Http\Controllers;

use App\Models\RentalBill;
use App\Models\RentalMeterReading;
use App\Models\RentalProperty;
use App\Models\RentalRoom;
use App\Rules\Own;
use App\Services\AccountBalanceService;
use App\Services\RentBillCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RentalBillController extends Controller
{
    private const RELATIONS = ['room.property', 'tenant', 'currency', 'payments.account'];

    public function __construct(
        private readonly RentBillCalculator $calculator,
        private readonly AccountBalanceService $balances,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'period' => ['nullable', 'date_format:Y-m'],
            'property_id' => ['nullable', 'integer'],
            'before' => ['nullable', 'date_format:Y-m'],
            'unpaid' => ['nullable', 'boolean'],
        ]);

        $bills = RentalBill::query()
            ->with(self::RELATIONS)
            ->when(isset($validated['period']), fn ($query) => $query->whereDate('period', $validated['period'].'-01'))
            ->when(isset($validated['before']), fn ($query) => $query->whereDate('period', '<', $validated['before'].'-01'))
            ->when($request->boolean('unpaid'), fn ($query) => $query->unpaid())
            ->when(isset($validated['property_id']), fn ($query) => $query->whereHas('room', fn ($room) => $room->where('property_id', $validated['property_id'])))
            ->orderByDesc('period')
            ->orderBy('room_id')
            ->get();

        return response()->json(['data' => $bills->each(fn (RentalBill $bill): RentalBill => $this->present($bill))]);
    }

    /** The bill as it would be, without saving anything, so the total shows while the readings are typed. */
    public function preview(Request $request): JsonResponse
    {
        $validated = $request->validate($this->rules());
        $room = RentalRoom::query()->with('property')->findOrFail($validated['room_id']);

        return response()->json(['data' => $this->calculate($room, $validated)]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            ...$this->rules(),
            'due_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $room = RentalRoom::query()->with(['property', 'currentTenant'])->findOrFail($validated['room_id']);
        $period = CarbonImmutable::parse($validated['period'].'-01');
        if ($room->bills()->whereDate('period', $period->toDateString())->exists()) {
            throw ValidationException::withMessages([
                'period' => ["{$room->name} already has a bill for {$period->format('F Y')}."],
            ]);
        }

        $bill = DB::transaction(fn (): RentalBill => $this->createBill($room, $period, $validated));

        return response()->json(['data' => $this->present($bill->load(self::RELATIONS))], 201);
    }

    /**
     * Meter day: the bills of many rooms of one property at once. Every row is checked first, and if any
     * is wrong nothing is saved, with each error named after its row, such as rooms.2.electricity_reading.
     */
    public function storeMany(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'property_id' => ['required', 'integer', new Own(RentalProperty::class)],
            'period' => ['required', 'date_format:Y-m'],
            'read_on' => ['nullable', 'date'],
            'rooms' => ['required', 'array', 'min:1', 'max:200'],
            'rooms.*.room_id' => ['required', 'integer', 'distinct'],
            ...collect(RentalMeterReading::METERS)->flatMap(fn (string $meter): array => [
                "rooms.*.{$meter}_reading" => ['nullable', 'numeric', 'min:0'],
                "rooms.*.{$meter}_start" => ['nullable', 'numeric', 'min:0'],
            ])->all(),
        ]);
        $period = CarbonImmutable::parse($validated['period'].'-01');
        $rooms = RentalRoom::query()
            ->with(['property', 'currentTenant'])
            ->where('property_id', $validated['property_id'])
            ->whereIn('id', array_column($validated['rooms'], 'room_id'))
            ->get()
            ->keyBy('id');
        $billed = RentalBill::query()
            ->whereIn('room_id', $rooms->keys())
            ->whereDate('period', $period->toDateString())
            ->pluck('room_id')
            ->all();

        $bills = DB::transaction(function () use ($validated, $period, $rooms, $billed): array {
            $bills = [];
            $errors = [];
            foreach ($validated['rooms'] as $index => $row) {
                $room = $rooms->get($row['room_id']);
                if ($room === null) {
                    $errors["rooms.{$index}.room_id"] = ['This room is not in this property.'];

                    continue;
                }
                if (in_array($room->id, $billed, true)) {
                    $errors["rooms.{$index}.room_id"] = ["{$room->name} already has a bill for {$period->format('F Y')}."];

                    continue;
                }
                try {
                    $bills[] = $this->createBill($room, $period, [...$row, 'read_on' => $validated['read_on'] ?? null]);
                } catch (ValidationException $exception) {
                    foreach ($exception->errors() as $field => $messages) {
                        $errors["rooms.{$index}.{$field}"] = $messages;
                    }
                }
            }
            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            return $bills;
        });

        return response()->json([
            'data' => collect($bills)->map(fn (RentalBill $bill): RentalBill => $this->present($bill->load(self::RELATIONS)))->all(),
        ], 201);
    }

    public function show(RentalBill $rentalBill): JsonResponse
    {
        return response()->json(['data' => $this->present($rentalBill->load(self::RELATIONS))]);
    }

    /** New readings work the bill out again, but only before anything is paid on it. */
    public function update(Request $request, RentalBill $rentalBill): JsonResponse
    {
        $readingFields = ['read_on', 'electricity_reading', 'water_reading', 'electricity_start', 'water_start'];
        $validated = $request->validate([
            ...collect($this->rules())->only($readingFields)->all(),
            'due_date' => ['sometimes', 'required', 'date'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        DB::transaction(function () use ($rentalBill, $validated, $readingFields): void {
            if (array_intersect(array_keys($validated), $readingFields) !== []) {
                if ($rentalBill->payments()->exists()) {
                    throw ValidationException::withMessages([
                        'electricity_reading' => ['This bill already has a payment. Delete the payment first to change the readings.'],
                    ]);
                }
                $room = $rentalBill->room()->with('property')->firstOrFail();
                $values = [...$this->currentReadings($rentalBill), ...$validated];
                $rentalBill->fill($this->calculate($room, $values, $rentalBill));
                $this->saveReadings($rentalBill, $values);
            }
            $rentalBill->fill(collect($validated)->only(['due_date', 'notes'])->all())->save();
        });

        return response()->json(['data' => $this->present($rentalBill->refresh()->load(self::RELATIONS))]);
    }

    /** Its payments go too, and with them the rent they put in the accounts. */
    public function destroy(Request $request, RentalBill $rentalBill): JsonResponse
    {
        $rentalBill->load('payments.transaction');
        $this->balances->guard(
            $rentalBill->payments->map(fn ($payment) => $payment->transaction?->account_id)->all(),
            $request->user(),
            function () use ($rentalBill): void {
                $rentalBill->payments->each(fn ($payment) => $payment->transaction?->delete());
                $rentalBill->delete();
            },
        );

        return response()->json(status: 204);
    }

    /**
     * Works the bill out, saves it with its readings, and so moves the room's starting point on.
     *
     * @param  array<string, mixed>  $values
     */
    private function createBill(RentalRoom $room, CarbonImmutable $period, array $values): RentalBill
    {
        $bill = RentalBill::query()->create([
            'room_id' => $room->id,
            'tenant_id' => $room->currentTenant?->id,
            'period' => $period->toDateString(),
            'due_date' => $values['due_date'] ?? $this->dueDate($room, $period),
            ...$this->calculate($room, $values),
            'notes' => $values['notes'] ?? null,
        ]);
        $this->saveReadings($bill, $values);

        return $bill;
    }

    /** @return array<string, list<mixed>> */
    private function rules(): array
    {
        return [
            'room_id' => ['required', 'integer', new Own(RentalRoom::class)],
            'period' => ['required', 'date_format:Y-m'],
            'read_on' => ['nullable', 'date'],
            'electricity_reading' => ['nullable', 'numeric', 'min:0'],
            'water_reading' => ['nullable', 'numeric', 'min:0'],
            'electricity_start' => ['nullable', 'numeric', 'min:0'],
            'water_start' => ['nullable', 'numeric', 'min:0'],
        ];
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array{lines: list<array<string, mixed>>, total_amount: float, currency_id: int}
     */
    private function calculate(RentalRoom $room, array $values, ?RentalBill $bill = null): array
    {
        $readOn = CarbonImmutable::parse($values['read_on'] ?? now()->toDateString());
        $readings = [];
        $starting = [];
        foreach (RentalMeterReading::METERS as $meter) {
            $readings[$meter] = $values["{$meter}_reading"] ?? null;
            $starting[$meter] = $values["{$meter}_start"] ?? null;
            // A bill worked out again keeps the starting number it was first given.
            if ($bill !== null && $starting[$meter] === null && $this->calculator->previousReading($room, $meter, $readOn, $bill->id) === null) {
                $starting[$meter] = collect($bill->lines)->firstWhere('kind', $meter)['previous'] ?? null;
            }
        }

        return $this->calculator->calculate($room, $readOn, $readings, $starting, $bill?->id);
    }

    /**
     * The readings a bill was made with, so changing one keeps the others.
     *
     * @return array<string, mixed>
     */
    private function currentReadings(RentalBill $bill): array
    {
        $values = [];
        foreach ($bill->lines as $line) {
            if (in_array($line['kind'], RentalMeterReading::METERS, true)) {
                $values["{$line['kind']}_reading"] = $line['current'];
            }
        }
        $readOn = RentalMeterReading::query()->where('bill_id', $bill->id)->value('read_on');

        return [...$values, 'read_on' => $readOn?->toDateString() ?? $bill->created_at?->toDateString()];
    }

    /** @param  array<string, mixed>  $values */
    private function saveReadings(RentalBill $bill, array $values): void
    {
        RentalMeterReading::query()->where('bill_id', $bill->id)->delete();
        foreach (RentalMeterReading::METERS as $meter) {
            $reading = $values["{$meter}_reading"] ?? null;
            if ($reading !== null && $reading !== '') {
                RentalMeterReading::query()->create([
                    'room_id' => $bill->room_id,
                    'bill_id' => $bill->id,
                    'meter' => $meter,
                    'reading' => $reading,
                    'read_on' => $values['read_on'] ?? now()->toDateString(),
                ]);
            }
        }
    }

    /** The property's due day in the bill's month; a short month uses its last day. */
    private function dueDate(RentalRoom $room, CarbonImmutable $period): string
    {
        return $period->setDay(min($room->property->due_day, $period->daysInMonth))->toDateString();
    }

    private function present(RentalBill $bill): RentalBill
    {
        // The page has the QR picture from the property already: leaving it off keeps a month of bills light.
        $bill->room?->property?->makeHidden('payment_qr');

        return $bill->forceFill([
            'paid_amount' => $bill->paidAmount(),
            'balance_due' => $bill->balanceDue(),
            'status' => $bill->status(),
        ]);
    }
}
