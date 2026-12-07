<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AdjustMedicineStockRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $reason = $this->input('reason');
        $remarks = $this->input('remarks');
        $this->merge([
            'reason' => is_string($reason) ? trim(strip_tags($reason)) : $reason,
            'remarks' => is_string($remarks) ? trim(strip_tags($remarks)) : $remarks,
        ]);
    }

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $maxQuantity = $this->input('direction') === 'in' ? 999999 : 4294967295;
        $reasons = $this->input('direction') === 'in'
            ? ['new_purchase', 'supplier_delivery', 'returned_stock', 'other']
            : ['damaged', 'expired', 'inventory_correction', 'other'];

        return [
            'direction' => ['required', 'in:in,out'],
            'quantity' => [
                'bail',
                'required',
                'regex:/\A[0-9]+\z/',
                'numeric',
                'min:1',
                'max:'.$maxQuantity,
            ],
            'reason' => ['required', 'string', Rule::in($reasons)],
            'remarks' => ['nullable', 'string', 'max:1000'],
            'request_key' => ['required', 'uuid'],
        ];
    }

    public function messages(): array
    {
        return [
            'quantity.regex' => 'Quantity must be a whole number using digits only.',
            'quantity.min' => 'Quantity must be at least 1.',
            'quantity.max' => $this->input('direction') === 'in'
                ? 'Stock In quantity cannot exceed 999,999.'
                : 'Quantity exceeds the maximum supported stock balance.',
            'reason.in' => 'Select a valid reason for this stock movement.',
            'request_key.required' => 'The adjustment request is invalid. Close and reopen the form.',
        ];
    }
}
