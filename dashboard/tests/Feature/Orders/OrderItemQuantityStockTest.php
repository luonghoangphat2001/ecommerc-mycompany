<?php

namespace Tests\Feature\Orders;

use App\Ecommerce\Checkout\Actions\PlaceOrderAction;
use App\Ecommerce\Order\Contracts\OrderServiceInterface;
use App\Ecommerce\Order\DTOs\Order\OrderDataDTO;
use App\Ecommerce\Order\Enums\OrderStatus;
use App\Enums\ProductType;
use App\Models\ComboProductItem;
use App\Models\Inventory;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Settings\InventorySettings;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * An order item can take its stock from a warehouse or from the product itself, and a combo
 * takes the stock of its components. A new quantity and a cancellation must hit the same stock.
 */
class OrderItemQuantityStockTest extends TestCase
{
    use DatabaseTransactions;

    private const STOCK = 20;

    private const PRICE = 100000;

    private const SHIPPING = 35000;

    /**
     * @return array<string, array{ProductType, bool, int}>
     */
    public static function stockSources(): array
    {
        return [
            'simple product in a warehouse' => [ProductType::Simple, true, 1],
            'simple product without a warehouse' => [ProductType::Simple, false, 1],
            'variant in a warehouse' => [ProductType::Variable, true, 1],
            'variant without a warehouse' => [ProductType::Variable, false, 1],
            'combo of two units in a warehouse' => [ProductType::Combo, true, 2],
            'combo of two units without a warehouse' => [ProductType::Combo, false, 2],
        ];
    }

    #[DataProvider('stockSources')]
    public function test_stock_follows_the_quantity_until_the_order_is_cancelled(ProductType $type, bool $inWarehouse, int $unitsPerItem): void
    {
        $settings = app(InventorySettings::class);
        $settings->multi_warehouse_enabled = $inWarehouse;
        $settings->save();

        $stocked = $this->createProduct($type === ProductType::Combo ? ProductType::Simple : $type, self::STOCK);
        $variant = $type === ProductType::Variable
            ? $stocked->variants()->create(['sku' => 'V-' . uniqid(), 'price' => self::PRICE, 'qty' => self::STOCK, 'attributes' => ['size' => 'M'], 'is_active' => true])
            : null;
        if ($inWarehouse) {
            $this->stockWarehouse($stocked, $variant);
        }

        $sold = $stocked;
        if ($type === ProductType::Combo) {
            $sold = $this->createProduct(ProductType::Combo, 0);
            ComboProductItem::create(['parent_product_id' => $sold->id, 'shop_product_id' => $stocked->id, 'quantity' => $unitsPerItem, 'sort_order' => 0]);
        }
        $stockLeft = fn (): int => $this->stockLeft($stocked, $variant, $inWarehouse);

        $order = $this->placeOrder($sold, $variant, 2);
        $this->assertSame(self::STOCK - 2 * $unitsPerItem, $stockLeft());

        foreach ([5, 1, 3] as $quantity) {
            $this->changeQuantity($order, $quantity);
            $this->assertSame(self::STOCK - $quantity * $unitsPerItem, $stockLeft(), "quantity {$quantity}");
            $this->assertSame(self::STOCK - $quantity * $unitsPerItem, (int) $stocked->fresh()->total_stock, "total for quantity {$quantity}");
        }

        app(OrderServiceInterface::class)->updateStatus($order, OrderStatus::Cancelled);
        $this->assertSame(self::STOCK, $stockLeft());
        $this->assertSame(self::STOCK, (int) $stocked->fresh()->total_stock);
    }

    private function createProduct(ProductType $type, int $stock): Product
    {
        return Product::create([
            'name' => 'Quantity change ' . $type->value,
            'slug' => 'quantity-change-' . uniqid(),
            'sku' => 'QCH-' . uniqid(),
            'type' => $type,
            'price' => self::PRICE,
            'qty' => $stock,
            'total_stock' => $stock,
            'is_visible' => true,
            'apply_tax' => false,
        ]);
    }

    private function stockWarehouse(Product $product, ?ProductVariant $variant): void
    {
        $warehouse = Inventory::create(['name' => 'Quantity change', 'slug' => 'quantity-change-' . uniqid(), 'location' => 'HCM', 'is_active' => true]);
        DB::table('shop_product_inventory_stocks')->insert([
            'shop_product_id' => $product->id,
            'variant_id' => $variant?->id,
            'warehouse_id' => $warehouse->id,
            'stock_quantity' => self::STOCK,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function stockLeft(Product $product, ?ProductVariant $variant, bool $inWarehouse): int
    {
        return $inWarehouse
            ? (int) DB::table('shop_product_inventory_stocks')->where('shop_product_id', $product->id)->sum('stock_quantity')
            : (int) ($variant ?? $product)->fresh()->qty;
    }

    private function placeOrder(Product $product, ?ProductVariant $variant, int $quantity): Order
    {
        $address = ['first_name' => 'Quantity', 'last_name' => 'Change', 'phone' => '0900000000', 'country' => 'VN', 'street' => 'Test', 'city' => 'HCMC'];

        return app(PlaceOrderAction::class)->execute(new OrderDataDTO(
            customerId: null,
            email: 'quantity-change@example.com',
            phone: '0900000000',
            shippingAddress: $address,
            billingAddress: $address,
            items: [['product_id' => $product->id, 'variant_id' => $variant?->id, 'qty' => $quantity, 'price' => self::PRICE]],
            shippingMethod: 'flat_rate',
            grandTotal: $quantity * self::PRICE + self::SHIPPING,
        ));
    }

    private function changeQuantity(Order $order, int $quantity): void
    {
        app(OrderServiceInterface::class)->updateOrder($order, [
            'items' => [['id' => $order->items()->sole()->id, 'qty' => $quantity, 'unit_price' => self::PRICE]],
        ]);
    }
}
