<?php

namespace Tests\Feature\Orders;

use App\Models\Order;
use App\Models\Product;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class OrderContractTest extends TestCase
{
    use DatabaseTransactions;

    public function test_order_collection_requires_authentication(): void
    {
        $this->getJson('/api/v1/orders')
            ->assertUnauthorized()
            ->assertJsonPath('success', false);
    }

    public function test_order_creation_route_returns_validation_error_for_invalid_payload(): void
    {
        $this->postJson('/api/v1/orders', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email', 'phone', 'shipping_address', 'items', 'payment_method', 'grand_total']);
    }

    public function test_guest_can_place_order_without_logging_in(): void
    {
        Event::fake();

        $product = Product::factory()->create([
            'type' => 'simple',
            'price' => 150000,
            'sale_price' => null,
            'qty' => 20,
            'total_stock' => 20,
            'is_visible' => true,
            'apply_tax' => false,
        ]);

        $payload = [
            'email' => 'guest-buyer@example.com',
            'phone' => '0901234567',
            'shipping_address' => [
                'first_name' => 'Guest',
                'last_name' => 'Buyer',
                'email' => 'guest-buyer@example.com',
                'phone' => '0901234567',
                'country' => 'VN',
                'street' => '123 Le Loi',
                'city' => 'Ho Chi Minh',
            ],
            'items' => [
                [
                    'product_id' => $product->id,
                    'qty' => 2,
                    'price' => 150000,
                ],
            ],
            'shipping_method' => 'flat_rate',
            'payment_method' => 'cod',
            'grand_total' => 300000,
        ];

        $response = $this->postJson('/api/v1/orders', $payload);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.total', 300000);

        $orderId = $response->json('data.id');
        $order = Order::find($orderId);

        $this->assertNotNull($order);
        $this->assertNull($order->user_id);
        $this->assertSame('guest-buyer@example.com', $order->shippingAddress?->email);
    }

    public function test_guest_checkout_does_not_underflow_unsigned_total_stock_when_qty_is_positive(): void
    {
        Event::fake();

        $product = Product::factory()->create([
            'type' => 'simple',
            'price' => 220000,
            'sale_price' => null,
            'qty' => 7,
            'total_stock' => 0,
            'is_visible' => true,
            'apply_tax' => false,
        ]);

        $payload = [
            'email' => 'guest-buyer@example.com',
            'phone' => '0901234567',
            'shipping_address' => [
                'first_name' => 'Guest',
                'last_name' => 'Buyer',
                'email' => 'guest-buyer@example.com',
                'phone' => '0901234567',
                'country' => 'vn',
                'street' => '123 Le Loi',
                'city' => 'Hồ Chí Minh',
                'state' => 'Hồ Chí Minh',
                'region' => '1',
                'sub_region' => 'Bến Nghé',
            ],
            'items' => [
                [
                    'product_id' => $product->id,
                    'qty' => 1,
                    'price' => 220000,
                ],
            ],
            'shipping_method' => 'flat_rate',
            'payment_method' => 'cod',
            'grand_total' => 220000,
        ];

        $this->postJson('/api/v1/orders', $payload)
            ->assertCreated()
            ->assertJsonPath('success', true);

        $product->refresh();
        $this->assertSame(6, (int) $product->qty);
        $this->assertSame(0, (int) $product->total_stock);
    }
}
