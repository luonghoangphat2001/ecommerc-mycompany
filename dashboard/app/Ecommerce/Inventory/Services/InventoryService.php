<?php

namespace App\Ecommerce\Inventory\Services;

use App\Ecommerce\Inventory\Contracts\InventoryRepositoryInterface;
use App\Ecommerce\Inventory\Contracts\InventoryServiceInterface;
use App\Enums\InventoryRecordStatus;
use App\Enums\InventoryRecordType;
use App\Models\Inventory;
use App\Models\InventoryRecord;
use App\Models\InventoryRecordItem;
use App\Models\Product;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InventoryService implements InventoryServiceInterface
{
    protected InventoryRepositoryInterface $inventoryRepository;

    public function __construct(InventoryRepositoryInterface $inventoryRepository)
    {
        $this->inventoryRepository = $inventoryRepository;
    }

    public function paginateWarehouseStocks(int $warehouseId, int $perPage = 25): LengthAwarePaginator
    {
        return $this->inventoryRepository->paginateWarehouseStocks($warehouseId, $perPage);
    }

    public function findWarehouseOrFail(int $warehouseId): Inventory
    {
        return $this->inventoryRepository->findWarehouseOrFail($warehouseId);
    }

    /**
     * Process Inventory Record and record atomic movements.
     *
     * The record is locked first, so two requests cannot apply the same record twice.
     *
     * @throws ValidationException
     */
    public function processRecord(int $recordId): bool
    {
        return DB::transaction(function () use ($recordId) {
            $record = $this->lockDraftRecord($recordId);

            foreach ($record->items as $item) {
                match ($record->type) {
                    InventoryRecordType::In => $this->adjustStock($item->shop_product_id, $item->warehouse_id, $item->quantity, 'record', $record->id),
                    InventoryRecordType::Out => $this->adjustStock($item->shop_product_id, $item->warehouse_id, -$item->quantity, 'record', $record->id),
                    InventoryRecordType::Transfer => $this->transferStock($item, $record->id),
                };
            }

            $record->update(['status' => InventoryRecordStatus::Completed]);

            return true;
        }, 3);
    }

    /**
     * Lock a record for the current transaction and make sure it is still a draft.
     * A processed record has already changed the stock, so it can no longer be edited.
     *
     * @throws ValidationException
     */
    public function lockDraftRecord(int $recordId): InventoryRecord
    {
        $record = InventoryRecord::query()->lockForUpdate()->findOrFail($recordId);

        if ($record->status !== InventoryRecordStatus::Draft) {
            throw ValidationException::withMessages([
                'record' => [__('messages.record_already_processed')],
            ]);
        }

        return $record;
    }

    /**
     * Replace a draft record's lines atomically before it is processed.
     *
     * @throws ValidationException
     */
    public function replaceRecordItems(InventoryRecord $record, array $items): void
    {
        DB::transaction(function () use ($record, $items): void {
            $this->lockDraftRecord($record->id);
            $record->items()->delete();

            foreach ($items as $item) {
                if (! isset($item['shop_product_id'], $item['warehouse_id'], $item['quantity'])
                    || empty($item['shop_product_id'])) {
                    continue;
                }

                InventoryRecordItem::create([
                    'warehouse_record_id' => $record->id,
                    'shop_product_id' => (int) $item['shop_product_id'],
                    'warehouse_id' => (int) $item['warehouse_id'],
                    'target_warehouse_id' => ! empty($item['target_warehouse_id']) ? (int) $item['target_warehouse_id'] : null,
                    'quantity' => max(1, (int) $item['quantity']),
                ]);
            }
        });
    }

    /**
     * Move stock between two warehouses. The product total does not change.
     *
     * @throws ValidationException
     */
    protected function transferStock(InventoryRecordItem $item, int $recordId): void
    {
        $targetId = (int) $item->target_warehouse_id;

        if ($targetId === 0 || $targetId === (int) $item->warehouse_id) {
            throw ValidationException::withMessages([
                'record' => [__('messages.transfer_target_required')],
            ]);
        }

        // Record lines do not say which variant is moved.
        if (DB::table('shop_product_inventory_stocks')
            ->where('shop_product_id', $item->shop_product_id)
            ->whereNotNull('variant_id')
            ->exists()) {
            throw ValidationException::withMessages([
                'record' => [__('messages.transfer_variant_unsupported')],
            ]);
        }

        $this->adjustStock($item->shop_product_id, $item->warehouse_id, -$item->quantity, 'transfer_out', $recordId);
        $this->adjustStock($item->shop_product_id, $targetId, $item->quantity, 'transfer_in', $recordId);
    }

    protected function adjustStock(int $productId, int $warehouseId, int $quantityDelta, string $refType, int $refId): void
    {
        $currentStock = $this->inventoryRepository->getStock($productId, $warehouseId);
        $newStock = $quantityDelta >= 0
            ? $this->inventoryRepository->addStock($productId, $warehouseId, $quantityDelta)
            : $this->inventoryRepository->deductStock($productId, $warehouseId, abs($quantityDelta));

        $this->inventoryRepository->recordMovement([
            'shop_product_id' => $productId,
            'warehouse_id' => $warehouseId,
            'movement_type' => $refType,
            'source_type' => \App\Models\InventoryRecord::class,
            'source_id' => $refId,
            'prev_stock' => $currentStock,
            'quantity_changed' => $quantityDelta,
            'new_stock' => $newStock,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->adjustProductTotalStock($productId, $quantityDelta);
    }

    protected function adjustProductTotalStock(int $productId, int $quantity): void
    {
        $product = Product::find($productId);

        if ($product) {
            $product->increment('total_stock', $quantity);
        }
    }
}
