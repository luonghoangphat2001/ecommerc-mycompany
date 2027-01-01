<?php

namespace App\Ecommerce\Workspace\Services;

use App\Enums\PurchaseOrderStatus;
use App\Models\Department;
use App\Models\DepartmentPurchaseOrder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

/**
 * Creates the purchase order drafts that agents propose. A draft is not an order:
 * it does not change stock and stays a draft until somebody edits it on the dashboard.
 */
class PurchaseOrderDraftService
{
    private const DEPARTMENT_CODE = 'logistics';

    /**
     * Create the draft, or return the one an earlier request with the same key created.
     * `wasRecentlyCreated` tells the two apart.
     *
     * @param  array{supplier_name: string, total_amount: int|float|string, expected_delivery_date: string}  $data
     * @return DepartmentPurchaseOrder|null null when the key was used for a different request
     */
    public function create(string $idempotencyKey, array $data): ?DepartmentPurchaseOrder
    {
        $hash = $this->hash($data);

        $existing = $this->find($idempotencyKey);
        if ($existing) {
            return $this->sameRequest($existing, $hash);
        }

        $departmentId = Department::query()->where('code', self::DEPARTMENT_CODE)->valueOrFail('id');

        try {
            return DepartmentPurchaseOrder::create([
                'department_id' => $departmentId,
                'po_number' => 'PO-DRAFT-' . now()->format('Ymd') . '-' . Str::upper(Str::random(8)),
                'supplier_name' => $data['supplier_name'],
                'status' => PurchaseOrderStatus::Draft,
                'total_amount' => $data['total_amount'],
                'expected_delivery_date' => $data['expected_delivery_date'],
                'idempotency_key' => $idempotencyKey,
                'request_hash' => $hash,
            ]);
        } catch (UniqueConstraintViolationException $exception) {
            // Another request with the same key was saved between the lookup and the insert.
            $existing = $this->find($idempotencyKey);
            if (! $existing) {
                throw $exception;
            }

            return $this->sameRequest($existing, $hash);
        }
    }

    private function find(string $idempotencyKey): ?DepartmentPurchaseOrder
    {
        return DepartmentPurchaseOrder::query()->where('idempotency_key', $idempotencyKey)->first();
    }

    private function sameRequest(DepartmentPurchaseOrder $order, string $hash): ?DepartmentPurchaseOrder
    {
        return hash_equals((string) $order->request_hash, $hash) ? $order : null;
    }

    private function hash(array $data): string
    {
        return hash('sha256', json_encode([
            (string) $data['supplier_name'],
            number_format((float) $data['total_amount'], 2, '.', ''),
            (string) $data['expected_delivery_date'],
        ], JSON_THROW_ON_ERROR));
    }
}
