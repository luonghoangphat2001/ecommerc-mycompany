<?php

namespace App\Http\Requests\API;

class AgentPurchaseOrderDraftRequest extends ApiFormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge(['idempotency_key' => trim((string) $this->header('Idempotency-Key'))]);
    }

    public function rules(): array
    {
        return [
            'idempotency_key' => ['required', 'string', 'max:191'],
            'supplier_name' => ['required', 'string', 'max:255'],
            'total_amount' => ['required', 'numeric', 'min:0', 'max:9999999999999'],
            'expected_delivery_date' => ['required', 'date_format:Y-m-d'],
        ];
    }

    public function messages(): array
    {
        return array_merge(parent::messages(), [
            'idempotency_key.required' => 'The Idempotency-Key header is required.',
            'idempotency_key.max' => 'The Idempotency-Key header must not exceed 191 characters.',
        ]);
    }
}
