<?php

namespace App\Ecommerce\Inventory\Actions;

use App\Ecommerce\Inventory\Contracts\InventoryRepositoryInterface;
use App\Ecommerce\Product\Contracts\ProductRepositoryInterface;
use App\Ecommerce\Settings\Contracts\FeaturePolicyServiceInterface;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Settings\InventorySettings;
use App\Support\Media;
use Illuminate\Support\Facades\DB;

/**
 * Takes the quantity of an order item out of stock. Used when an order is placed
 * and when the quantity of a placed order changes.
 */
class DeductOrderItemStockAction
{
    public function __construct(
        protected ProductRepositoryInterface $productRepository,
        protected InventoryRepositoryInterface $inventoryRepository,
        protected DeductStockAction $deductStockAction,
        protected InventorySettings $inventorySettings,
        protected FeaturePolicyServiceInterface $featurePolicy,
    ) {}

    /**
     * Returns the item metadata. It records the stock sources that
     * RevertStockAction::revertOrderItem() needs to put the stock back.
     */
    public function execute(OrderItem $orderItem): array
    {
        $itemMetadata = [];
        $product = $this->productRepository->findForCheckout((int) $orderItem->shop_product_id);

        if (! $product) {
            return $itemMetadata;
        }

        $imageUrl = Media::productImage($product);
        if ($imageUrl) {
            $itemMetadata['image_url'] = $imageUrl;
        }

        $qty = (int) $orderItem->qty;
        $trackStock = $this->featurePolicy->isInventoryTrackingEnabled();

        // 1. Variable Product inventory deduction
        if ($product->isVariable() && $orderItem->variant_id) {
            $variant = $product->variants->firstWhere('id', $orderItem->variant_id)
                ?: $this->productRepository->findVariantForProduct($orderItem->variant_id, $product->id);
            if ($variant) {
                $allocated = null;
                if ($trackStock) {
                    $allocated = $this->inventorySettings->multi_warehouse_enabled
                        ? $this->findAndDeductFromInventory($product, $qty, $orderItem, $variant->id)
                        : null;
                    if (! $allocated) {
                        $this->decrementVariantStock($variant, $product, $qty);
                    }
                }

                $itemMetadata['product_type'] = 'variable';
                $itemMetadata['variant_id'] = $variant->id;
                $itemMetadata['variant_sku'] = $variant->sku;
                $itemMetadata['attributes'] = $variant->attributes;
                if ($allocated) {
                    $itemMetadata['stock_source'] = $allocated;
                }

                return $itemMetadata;
            }
        }

        // 2. Combo Product inventory deduction from components
        if ($product->isCombo()) {
            $componentSnapshots = [];

            foreach ($product->comboComponents as $component) {
                $componentQty = max(1, (int) $component->quantity);
                $totalDeductQty = $componentQty * $qty;
                $cProduct = $component->product;
                $cVariant = $component->variant;
                $allocation = null;

                if ($trackStock) {
                    if ($cVariant) {
                        $allocation = $this->inventorySettings->multi_warehouse_enabled
                            ? $this->findAndDeductFromInventory($cProduct, $totalDeductQty, $orderItem, $cVariant->id)
                            : null;
                        if (! $allocation) {
                            $this->decrementVariantStock($cVariant, $cProduct, $totalDeductQty);
                        }
                    } elseif ($cProduct) {
                        $allocation = $this->inventorySettings->multi_warehouse_enabled
                            ? $this->findAndDeductFromInventory($cProduct, $totalDeductQty, $orderItem)
                            : null;
                        if (! $allocation) {
                            $this->decrementProductStock($cProduct, $totalDeductQty);
                        }
                    }
                }

                $componentSnapshot = [
                    'component_id' => $component->id,
                    'product_id' => $component->shop_product_id,
                    'variant_id' => $component->product_variant_id,
                    'name' => $cProduct?->name ?? 'Component',
                    'qty_per_combo' => $componentQty,
                    'total_qty' => $totalDeductQty,
                    'unit_price' => $component->unit_price,
                    'tax_class_id' => $cVariant?->tax_class_id ?? $cProduct?->tax_class_id,
                ];
                if ($allocation) {
                    $componentSnapshot['stock_source'] = $allocation;
                }
                $componentSnapshots[] = $componentSnapshot;
            }

            $itemMetadata['product_type'] = 'combo';
            $itemMetadata['combo_components'] = $componentSnapshots;

            return $itemMetadata;
        }

        // 3. Simple Product inventory deduction
        $itemMetadata['product_type'] = 'simple';
        if ($trackStock) {
            if ($this->inventorySettings->multi_warehouse_enabled) {
                $allocation = $this->findAndDeductFromInventory($product, $qty, $orderItem);
                if ($allocation) {
                    $itemMetadata['inventory_id'] = $allocation['inventory_id'];
                    $itemMetadata['inventory_name'] = $allocation['inventory_name'];
                    $itemMetadata['stock_source'] = $allocation;
                } else {
                    $this->decrementProductStock($product, $qty);
                    $itemMetadata['inventory_id'] = null;
                    $itemMetadata['inventory_name'] = 'Default Stock';
                }
            } else {
                $this->decrementProductStock($product, $qty);
                $itemMetadata['inventory_id'] = null;
                $itemMetadata['inventory_name'] = 'Default Stock';
            }
        } else {
            $itemMetadata['inventory_id'] = null;
            $itemMetadata['inventory_name'] = 'Stock Tracking Disabled';
        }

        return $itemMetadata;
    }

    private function decrementVariantStock(ProductVariant $variant, ?Product $product, int $quantity): void
    {
        $qty = max(0, $quantity);
        if ($qty === 0) {
            return;
        }

        ProductVariant::whereKey($variant->id)->update([
            'qty' => DB::raw("CASE WHEN qty >= {$qty} THEN qty - {$qty} ELSE 0 END"),
        ]);

        if ($product) {
            Product::whereKey($product->id)->update([
                'total_stock' => DB::raw("CASE WHEN total_stock >= {$qty} THEN total_stock - {$qty} ELSE 0 END"),
            ]);
        }
    }

    private function decrementProductStock(Product $product, int $quantity): void
    {
        $qty = max(0, $quantity);
        if ($qty === 0) {
            return;
        }

        Product::whereKey($product->id)->update([
            'qty' => DB::raw("CASE WHEN qty >= {$qty} THEN qty - {$qty} ELSE 0 END"),
            'total_stock' => DB::raw("CASE WHEN total_stock >= {$qty} THEN total_stock - {$qty} ELSE 0 END"),
        ]);
    }

    /**
     * Find inventory with stock and deduct from it.
     */
    private function findAndDeductFromInventory($product, int $qty, OrderItem $orderItem, ?int $variantId = null): ?array
    {
        $relation = $variantId
            ? $this->productRepository->findVariantById($variantId)?->inventories()
            : $product->inventories();
        if (! $relation) {
            return null;
        }

        $inventory = $relation
            ->where('is_active', true)
            ->wherePivot('stock_quantity', '>=', $qty)
            ->orderByDesc('shop_product_inventory_stocks.stock_quantity')
            ->first();

        if ($inventory) {
            $before = $this->inventoryRepository->getStock($product->id, $inventory->id);
            $this->deductStockAction->execute($product->id, $inventory->id, $qty, $variantId);
            $after = $this->inventoryRepository->getStock($product->id, $inventory->id);
            $movementId = $this->inventoryRepository->recordMovement([
                'shop_product_id' => $product->id,
                'warehouse_id' => $inventory->id,
                'variant_id' => $variantId,
                'movement_type' => 'order_stock_deduction',
                'source_type' => OrderItem::class,
                'source_id' => $orderItem->id,
                'prev_stock' => $before,
                'quantity_changed' => -$qty,
                'new_stock' => $after,
            ]);

            return [
                'inventory_id' => $inventory->id,
                'inventory_name' => $inventory->name,
                'warehouse_id' => $inventory->id,
                'variant_id' => $variantId,
                'quantity' => $qty,
                'movement_reference' => "order_item:{$orderItem->id}:inventory:{$inventory->id}",
                'movement_recorded' => $movementId,
            ];
        }

        return null;
    }
}
