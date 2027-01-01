<?php

namespace App\Ecommerce\Order\Actions;

use App\Ecommerce\Inventory\Actions\DeductOrderItemStockAction;
use App\Ecommerce\Inventory\Actions\RevertStockAction;
use App\Ecommerce\Product\Contracts\ProductRepositoryInterface;
use App\Ecommerce\Settings\Contracts\FeaturePolicyServiceInterface;
use App\Models\OrderItem;
use App\Support\Admin;
use App\Traits\HandleTransactions;
use Illuminate\Validation\ValidationException;

class ChangeOrderItemQuantityAction
{
    use HandleTransactions;

    public function __construct(
        protected RevertStockAction $revertStockAction,
        protected DeductOrderItemStockAction $deductOrderItemStockAction,
        protected ProductRepositoryInterface $productRepository,
        protected FeaturePolicyServiceInterface $featurePolicy,
    ) {}

    /**
     * The old quantity goes back to stock before the new one is taken, so the item keeps
     * a single deduction and a later cancellation returns exactly what the order holds.
     *
     * @throws ValidationException when the goods already left the warehouse or the stock is too low
     */
    public function execute(OrderItem $item, int $quantity): void
    {
        $status = $item->order->status;
        if (! $status->allowsQuantityChange()) {
            throw ValidationException::withMessages([
                'items' => [__('admin.order.quantity_locked', ['status' => Admin::orderStatus($status)])],
            ]);
        }

        if (! $this->featurePolicy->isInventoryTrackingEnabled()) {
            $item->update(['qty' => $quantity]);

            return;
        }

        $this->useTransaction(function () use ($item, $quantity) {
            $this->revertStockAction->revertOrderItem($item, 'Order quantity changed');
            $this->ensureAvailable($item, $quantity);

            $item->qty = $quantity;
            $item->metadata = $this->deductOrderItemStockAction->execute($item);
            $item->save();
        });
    }

    private function ensureAvailable(OrderItem $item, int $quantity): void
    {
        $source = $item->variant_id
            ? $this->productRepository->findVariantById($item->variant_id)
            : $this->productRepository->findForCheckout((int) $item->shop_product_id);

        if (($source?->available_stock ?? 0) < $quantity) {
            throw ValidationException::withMessages(['items' => [__('messages.insufficient_stock')]]);
        }
    }
}
