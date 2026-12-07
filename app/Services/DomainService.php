<?php

namespace App\Services;

use App\Models\Doctor;
use App\Models\Medicine;
use App\Models\Patient;
use App\Models\DispenseRecord;
use App\Models\StockMovement;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class DomainService
{
    private const MAX_STOCK_BALANCE = 4294967295;

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * Trim and strip HTML tags from every string value in the array.
     */
    private function sanitize(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($value)) {
                $data[$key] = trim(strip_tags($value));
            }
        }

        return $data;
    }

    private function priceToCents(string $price): int
    {
        [$whole, $fraction] = array_pad(explode('.', $price, 2), 2, '');

        return ((int) $whole * 100) + (int) str_pad(substr($fraction, 0, 2), 2, '0');
    }

    private function formatCents(int $cents): string
    {
        return intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    // -------------------------------------------------------------------------
    // Patients
    // -------------------------------------------------------------------------

    public function createPatient(array $data): Patient
    {
        return Patient::create($this->sanitize($data));
    }

    public function updatePatient(Patient $patient, array $data): Patient
    {
        $patient->update($this->sanitize($data));

        return $patient->refresh();
    }

    // -------------------------------------------------------------------------
    // Doctors
    // -------------------------------------------------------------------------

    public function createDoctor(array $data): Doctor
    {
        $data = $this->sanitize($data);
        $data['doctor_license_no'] = strtoupper($data['doctor_license_no']);

        return Doctor::create($data);
    }

    public function updateDoctor(Doctor $doctor, array $data): Doctor
    {
        $data = $this->sanitize($data);
        $data['doctor_license_no'] = strtoupper($data['doctor_license_no']);
        $doctor->update($data);

        return $doctor->refresh();
    }

    // -------------------------------------------------------------------------
    // Medicines
    // -------------------------------------------------------------------------

    public function createMedicine(array $data): Medicine
    {
        $data = $this->sanitize($data);
        $data['medicine_sku'] = strtoupper($data['medicine_sku']);
        unset($data['stock_quantity']);

        return DB::transaction(function () use ($data) {
            $medicine = Medicine::create($data);
            $this->recordOpeningStock($medicine);

            return $medicine;
        });
    }

    public function recordOpeningStock(Medicine $medicine): void
    {
        if ($medicine->stock_quantity > 0) {
            $this->recordStockMovement(
                $medicine,
                'opening',
                $medicine->stock_quantity,
                0,
                $medicine->stock_quantity,
                'Opening stock',
            );
        }
    }

    public function updateMedicine(Medicine $medicine, array $data): Medicine
    {
        $data = $this->sanitize($data);
        $data['medicine_sku'] = strtoupper($data['medicine_sku']);
        unset($data['stock_quantity']);

        return DB::transaction(function () use ($medicine, $data) {
            $locked = Medicine::query()->lockForUpdate()->findOrFail($medicine->id);
            $locked->update($data);

            return $locked->refresh();
        });
    }

    public function adjustMedicineStock(Medicine $medicine, array $data): StockMovement
    {
        $data = $this->sanitize($data);

        return DB::transaction(function () use ($medicine, $data) {
            $lockedMedicine = Medicine::query()->lockForUpdate()->findOrFail($medicine->id);
            $quantityValue = $data['quantity'] ?? null;
            $direction = $data['direction'] ?? null;
            $reason = $data['reason'] ?? null;
            $maxQuantity = $direction === 'in' ? 999999 : self::MAX_STOCK_BALANCE;

            if (
                (! is_string($quantityValue) && ! is_int($quantityValue))
                || ! preg_match('/\A[0-9]+\z/', (string) $quantityValue)
                || (int) $quantityValue < 1
                || (int) $quantityValue > $maxQuantity
            ) {
                throw ValidationException::withMessages([
                    'quantity' => [
                        $direction === 'in'
                            ? 'Stock In quantity must be a whole number from 1 to 999,999.'
                            : 'Stock Out quantity must be a whole number within the supported stock balance.',
                    ],
                ]);
            }

            $allowedReasons = $direction === 'in'
                ? ['new_purchase', 'supplier_delivery', 'returned_stock', 'other']
                : ['damaged', 'expired', 'inventory_correction', 'other'];

            if (! in_array($direction, ['in', 'out'], true) || ! in_array($reason, $allowedReasons, true)) {
                throw ValidationException::withMessages([
                    'reason' => ['Select a valid reason for this stock movement.'],
                ]);
            }

            $quantity = (int) $quantityValue;
            $movementType = $direction === 'in' ? 'manual_in' : 'manual_out';
            $requestKey = $data['request_key'] ?? (string) Str::uuid();
            $remarks = $data['remarks'] ?? null;
            $existingMovement = StockMovement::query()
                ->where('request_key', $requestKey)
                ->first();

            if ($existingMovement) {
                if (
                    (int) $existingMovement->medicine_id === (int) $lockedMedicine->id
                    && $existingMovement->movement_type === $movementType
                    && $existingMovement->quantity === $quantity
                    && $existingMovement->reason === $reason
                    && $existingMovement->remarks === $remarks
                ) {
                    return $existingMovement;
                }

                throw ValidationException::withMessages([
                    'request_key' => ['This adjustment request was already used. Reopen the form to start a new adjustment.'],
                ]);
            }

            $previousBalance = $lockedMedicine->stock_quantity;
            $newBalance = $direction === 'in'
                ? $previousBalance + $quantity
                : $previousBalance - $quantity;

            if ($direction === 'out' && $quantity > $previousBalance) {
                throw ValidationException::withMessages([
                    'quantity' => ["Insufficient stock. Available: {$previousBalance}."],
                ]);
            }

            if ($newBalance > self::MAX_STOCK_BALANCE) {
                throw ValidationException::withMessages([
                    'quantity' => ['The resulting stock exceeds the maximum supported balance.'],
                ]);
            }

            $lockedMedicine->stock_quantity = $newBalance;
            $lockedMedicine->save();

            return $this->recordStockMovement(
                $lockedMedicine,
                $direction === 'in' ? 'manual_in' : 'manual_out',
                $quantity,
                $previousBalance,
                $newBalance,
                $reason,
                null,
                null,
                $remarks,
                $requestKey,
            );
        });
    }

    private function recordStockMovement(
        Medicine $medicine,
        string $type,
        int $quantity,
        int $previousBalance,
        int $newBalance,
        string $reason,
        ?DispenseRecord $record = null,
        ?int $dispenseItemId = null,
        ?string $remarks = null,
        ?string $requestKey = null,
    ): StockMovement {
        return $medicine->stockMovements()->create([
            'dispense_record_id' => $record?->id,
            'dispense_item_id' => $dispenseItemId,
            'user_id' => auth()->id(),
            'movement_type' => $type,
            'quantity' => $quantity,
            'previous_balance' => $previousBalance,
            'new_balance' => $newBalance,
            'reason' => $reason,
            'remarks' => $remarks,
            'request_key' => $requestKey,
        ]);
    }

    // -------------------------------------------------------------------------
    // Dispensing records
    // -------------------------------------------------------------------------

    /**
     * Create a new dispensing record and deduct stock.
     *
     * All stock deductions happen inside a single DB transaction with
     * row-level locks to prevent race conditions with concurrent requests.
     */
    public function createDispenseRecord(array $data): DispenseRecord
    {
        $data = $this->sanitize($data);
        $submissionKey = $data['submission_key'] ?? (string) Str::uuid();

        $existingRecord = $this->existingDispenseSubmission($submissionKey, $data);
        if ($existingRecord) {
            return $existingRecord;
        }

        try {
            return DB::transaction(function () use ($data, $submissionKey) {
                // Uppercase and persist the doctor's licence number while holding
                // an exclusive row lock so no other writer can touch it.
                $doctor = Doctor::query()->lockForUpdate()->findOrFail($data['doctor_id']);
                $doctor->doctor_license_no = strtoupper(trim($doctor->doctor_license_no));
                $doctor->save();

                $existingRecord = $this->existingDispenseSubmission($submissionKey, $data);
                if ($existingRecord) {
                    return $existingRecord;
                }

                $record = DispenseRecord::create([
                    'patient_id' => $data['patient_id'],
                    'doctor_id' => $doctor->id,
                    'dispense_date' => $data['dispense_date'],
                    'submission_key' => $submissionKey,
                ]);

                // Lock all requested medicine rows in ascending id order to
                // prevent deadlocks between concurrent dispensing requests.
                $medicineIds = collect($data['items'])
                    ->pluck('medicine_id')
                    ->sort()
                    ->values();

                $medicines = Medicine::query()
                    ->whereIn('id', $medicineIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                foreach (collect($data['items'])->sortBy('medicine_id') as $item) {
                    $medicine = $medicines->get($item['medicine_id']);

                    if (! $medicine) {
                        throw ValidationException::withMessages([
                            'items' => ['The selected medicine could not be found.'],
                        ]);
                    }

                    $quantity = (int) $item['quantity_dispensed'];

                    if ($medicine->stock_quantity < $quantity) {
                        throw ValidationException::withMessages([
                            'items' => [
                                "Insufficient stock for {$medicine->medicine_brand}. "
                                . "Available: {$medicine->stock_quantity}.",
                            ],
                        ]);
                    }

                    $unitPriceCents = $this->priceToCents((string) $medicine->unit_price);

                    $dispenseItem = $record->items()->create([
                        'medicine_id' => $medicine->id,
                        'quantity_dispensed' => $quantity,
                        'unit_price' => $this->formatCents($unitPriceCents),
                        'total_price' => $this->formatCents($unitPriceCents * $quantity),
                    ]);

                    $previousBalance = $medicine->stock_quantity;
                    $newBalance = $previousBalance - $quantity;
                    $medicine->stock_quantity = $newBalance;
                    $medicine->save();
                    $this->recordStockMovement(
                        $medicine,
                        'dispense',
                        $quantity,
                        $previousBalance,
                        $newBalance,
                        "Dispensed on record #{$record->id}",
                        $record,
                        $dispenseItem->id,
                    );
                }

                return $record->load(['patient', 'doctor', 'items.medicine']);
            });
        } catch (QueryException $exception) {
            $existingRecord = $this->existingDispenseSubmission($submissionKey, $data);
            if ($existingRecord) {
                return $existingRecord;
            }

            throw $exception;
        }
    }

    private function existingDispenseSubmission(string $submissionKey, array $data): ?DispenseRecord
    {
        $record = DispenseRecord::query()
            ->withTrashed()
            ->with('items')
            ->where('submission_key', $submissionKey)
            ->first();

        if (! $record) {
            return null;
        }

        $existingItems = $record->items
            ->mapWithKeys(fn ($item) => [
                (int) $item->medicine_id => (int) $item->quantity_dispensed,
            ])
            ->sortKeys()
            ->all();
        $requestedItems = collect($data['items'])
            ->mapWithKeys(fn (array $item) => [
                (int) $item['medicine_id'] => (int) $item['quantity_dispensed'],
            ])
            ->sortKeys()
            ->all();
        $recordDate = substr((string) $record->getRawOriginal('dispense_date'), 0, 10);

        if (
            $record->patient_id !== (int) $data['patient_id']
            || $record->doctor_id !== (int) $data['doctor_id']
            || $recordDate !== $data['dispense_date']
            || $existingItems !== $requestedItems
        ) {
            throw ValidationException::withMessages([
                'submission_key' => ['This submission key was already used for a different dispensing record.'],
            ]);
        }

        return $record->load(['patient', 'doctor', 'items.medicine']);
    }

    /**
     * Update an existing dispensing record.
     *
     * Stock from the old items is restored first, then new items are deducted.
     * Uses withTrashed() when restoring stock so that medicine rows that have
     * been soft-deleted (e.g. discontinued stock) don't cause a 404 error.
     */
    public function updateDispenseRecord(int $id, array $data): DispenseRecord
    {
        $data = $this->sanitize($data);

        return DB::transaction(function () use ($id, $data) {
            $record = DispenseRecord::query()
                ->lockForUpdate()
                ->with('items')
                ->findOrFail($id);

            $doctor = Doctor::query()->lockForUpdate()->findOrFail($data['doctor_id']);
            $doctor->doctor_license_no = strtoupper(trim($doctor->doctor_license_no));
            $doctor->save();

            // Collect all medicine IDs involved (old + new) and lock them in
            // ascending ID order to prevent deadlocks.
            $allMedicineIds = collect($data['items'])
                ->pluck('medicine_id')
                ->merge($record->items->pluck('medicine_id'))
                ->unique()
                ->sort()
                ->values();
            $previousMedicineIds = $record->items->pluck('medicine_id');

            $medicines = Medicine::withTrashed()
                ->whereIn('id', $allMedicineIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            // ── 1. Restore stock from previous items ───────────────────────
            foreach ($record->items as $oldItem) {
                $medicine = $medicines->get($oldItem->medicine_id);

                if (! $medicine) {
                    throw ValidationException::withMessages([
                        'items' => ['A previously dispensed medicine no longer exists.'],
                    ]);
                }

                $previousBalance = $medicine->stock_quantity;
                $medicine->stock_quantity += $oldItem->quantity_dispensed;
                $medicine->save();
                $this->recordStockMovement(
                    $medicine,
                    'reversal',
                    $oldItem->quantity_dispensed,
                    $previousBalance,
                    $medicine->stock_quantity,
                    "Reversed while updating dispensing record #{$record->id}",
                    $record,
                    $oldItem->id,
                );
            }

            // ── 2. Update the record header ────────────────────────────────
            $record->update([
                'patient_id'   => $data['patient_id'],
                'doctor_id'    => $doctor->id,
                'dispense_date' => $data['dispense_date'],
            ]);

            // ── 3. Replace items and deduct stock ──────────────────────────
            $record->items()->delete();

            foreach (collect($data['items'])->sortBy('medicine_id') as $item) {
                $medicine = $medicines->get($item['medicine_id']);

                if (! $medicine) {
                    throw ValidationException::withMessages([
                        'items' => ['The selected medicine could not be found.'],
                    ]);
                }

                if ($medicine->trashed() && ! $previousMedicineIds->contains($medicine->id)) {
                    throw ValidationException::withMessages([
                        'items' => ['Archived medicines cannot be added to a dispensing record.'],
                    ]);
                }

                $quantity = (int) $item['quantity_dispensed'];

                if ($medicine->stock_quantity < $quantity) {
                    throw ValidationException::withMessages([
                        'items' => [
                            "Insufficient stock for {$medicine->medicine_brand}. "
                            . "Available: {$medicine->stock_quantity}.",
                        ],
                    ]);
                }

                $unitPriceCents = $this->priceToCents((string) $medicine->unit_price);

                $dispenseItem = $record->items()->create([
                    'medicine_id'        => $medicine->id,
                    'quantity_dispensed' => $quantity,
                    'unit_price'         => $this->formatCents($unitPriceCents),
                    'total_price'        => $this->formatCents($unitPriceCents * $quantity),
                ]);

                $previousBalance = $medicine->stock_quantity;
                $medicine->stock_quantity -= $quantity;
                $medicine->save();
                $this->recordStockMovement(
                    $medicine,
                    'dispense',
                    $quantity,
                    $previousBalance,
                    $medicine->stock_quantity,
                    "Dispensed on record #{$record->id}",
                    $record,
                    $dispenseItem->id,
                );
            }

            return $record->load(['patient', 'doctor', 'items.medicine']);
        });
    }
}
