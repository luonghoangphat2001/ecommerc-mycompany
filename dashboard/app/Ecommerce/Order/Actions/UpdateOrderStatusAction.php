<?php

namespace App\Ecommerce\Order\Actions;

use App\Ecommerce\Inventory\Actions\RevertStockAction;
use App\Ecommerce\Order\Concerns\LocksOrderForUpdate;
use App\Ecommerce\Order\Contracts\OrderRepositoryInterface;
use App\Ecommerce\Order\Enums\OrderStatus;
use App\Models\Order;
use App\Support\Admin;
use App\Traits\HandleTransactions;
use Illuminate\Validation\ValidationException;

/**
 * The only place that changes the status of a placed order, so that no caller can skip
 * the life cycle rules or leave the stock of a cancelled order behind.
 */
class UpdateOrderStatusAction
{
    use HandleTransactions;
    use LocksOrderForUpdate;

    public function __construct(
        protected OrderRepositoryInterface $orderRepository,
        protected RevertStockAction $revertStockAction,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes  Other order columns to save with the status.
     *
     * @throws ValidationException when the order cannot move to the new status
     */
    public function execute(Order $order, OrderStatus $newStatus, array $attributes = []): bool
    {
        return $this->useTransaction(function () use ($order, $newStatus, $attributes) {
            $order = $this->lockOrderForUpdate($order);

            // Repeating a transition must not restore stock twice.
            if ($order->status === $newStatus) {
                return true;
            }

            $this->ensureAllowed($order, $newStatus);

            if ($newStatus === OrderStatus::Cancelled) {
                foreach ($order->items as $item) {
                    $this->revertStockAction->revertOrderItem($item);
                }
                $attributes['cancelled_at'] = now();
            }

            return $this->orderRepository->update($order->id, ['status' => $newStatus, ...$attributes]);
        });
    }

    /**
     * @throws ValidationException when the order cannot move to the new status
     */
    public function ensureAllowed(Order $order, OrderStatus $newStatus): void
    {
        if (! $order->status->canTransitionTo($newStatus)) {
            throw ValidationException::withMessages([
                'status' => [__('admin.order.transition_not_allowed', [
                    'from' => Admin::orderStatus($order->status),
                    'to' => Admin::orderStatus($newStatus),
                ])],
            ]);
        }
    }
}
