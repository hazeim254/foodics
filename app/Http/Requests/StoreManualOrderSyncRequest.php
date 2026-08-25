<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreManualOrderSyncRequest extends FormRequest
{
    protected $errorBag = 'manualSync';

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            'order_ids' => ['required', 'string'],
            'normalized_order_ids' => ['required', 'array', 'min:1', 'max:50'],
            'normalized_order_ids.*' => ['required', 'uuid', 'distinct:strict'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'order_ids.required' => __('Enter at least one Foodics order ID.'),
            'normalized_order_ids.required' => __('Enter at least one Foodics order ID.'),
            'normalized_order_ids.max' => __('You may sync up to 50 orders at a time.'),
            'normalized_order_ids.*.uuid' => __(':attribute must be a valid Foodics order UUID.'),
            'normalized_order_ids.*.distinct' => __(':attribute duplicates another Foodics order ID.'),
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        $attributes = [];

        foreach ($this->input('order_id_line_numbers', []) as $index => $lineNumber) {
            $attributes["normalized_order_ids.{$index}"] = __('line :number', ['number' => $lineNumber]);
        }

        return $attributes;
    }

    /** @return array<int, string> */
    public function orderIds(): array
    {
        return $this->validated('normalized_order_ids');
    }

    protected function prepareForValidation(): void
    {
        $lines = preg_split('/\R/u', (string) $this->input('order_ids')) ?: [];
        $orderIds = [];
        $lineNumbers = [];

        foreach ($lines as $index => $line) {
            $orderId = trim($line);

            if ($orderId === '') {
                continue;
            }

            $orderIds[] = $orderId;
            $lineNumbers[] = $index + 1;
        }

        $this->merge([
            'normalized_order_ids' => $orderIds,
            'order_id_line_numbers' => $lineNumbers,
        ]);
    }
}
