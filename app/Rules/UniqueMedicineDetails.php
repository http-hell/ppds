<?php

namespace App\Rules;

use App\Models\Medicine;
use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;

class UniqueMedicineDetails implements DataAwareRule, ValidationRule
{
    private array $data = [];

    public function __construct(private ?int $ignoreId = null) {}

    public function setData(array $data)
    {
        $this->data = $data;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $genericName = $this->normalize($this->data['generic_name'] ?? null);
        $medicineBrand = $this->normalize($this->data['medicine_brand'] ?? null);
        $dosageForm = $this->normalize($this->data['dosage_form'] ?? null);
        $dosageMg = $this->normalizeStrength($this->data['dosage_mg'] ?? null);

        if ($genericName === '' || $dosageMg === null) {
            return;
        }

        $duplicateExists = Medicine::query()
            ->whereNull('deleted_at')
            ->where('dosage_mg', $dosageMg)
            ->when(
                $this->ignoreId !== null,
                fn ($query) => $query->where('id', '!=', $this->ignoreId),
            )
            ->get(['generic_name', 'medicine_brand', 'dosage_form'])
            ->contains(fn (Medicine $medicine) =>
                $this->normalize($medicine->generic_name) === $genericName
                && $this->normalize($medicine->medicine_brand) === $medicineBrand
                && $this->normalize($medicine->dosage_form) === $dosageForm
            );

        if ($duplicateExists) {
            $fail('This medicine already exists with the same details.');
        }
    }

    private function normalize(mixed $value): string
    {
        if (! is_string($value)) {
            return '';
        }

        $collapsed = preg_replace('/\s+/u', ' ', trim($value));

        return mb_strtolower(trim($collapsed ?? $value));
    }

    private function normalizeStrength(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        if (! is_string($value) || ! preg_match('/\A\d+\z/', $value)) {
            return null;
        }

        return (int) $value;
    }
}
