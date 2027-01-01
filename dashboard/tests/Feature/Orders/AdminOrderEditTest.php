<?php

namespace Tests\Feature\Orders;

use App\Ecommerce\Checkout\Actions\PlaceOrderAction;
use App\Ecommerce\Order\DTOs\Order\OrderDataDTO;
use App\Ecommerce\Order\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\ProductType;
use App\Enums\RefundType;
use App\Models\Inventory;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AdminOrderEditTest extends TestCase
{
    use DatabaseTransactions;

    private User $superAdmin;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
        $this->superAdmin = User::factory()->create();
        $this->superAdmin->assignRole('super_admin');

        $this->order = $this->placeOrder();
    }

    public function test_edit_page_lists_the_items_of_the_order(): void
    {
        $item = $this->order->items()->sole();

        $this->openEditPage()
            ->assertOk()
            ->assertSee($item->name)
            ->assertSee('name="items[0][id]" value="' . $item->id . '"', false);
    }

    public function test_changing_only_the_status_keeps_the_rest_of_the_order(): void
    {
        $before = $this->order->fresh();
        $itemBefore = $before->items()->sole();

        $this->submitEditForm(['status' => OrderStatus::Processing->value])
            ->assertRedirect(route('admin.orders.show', $this->order->id))
            ->assertSessionHasNoErrors();

        $after = $this->order->fresh();
        $itemAfter = $after->items()->sole();
        $this->assertSame(OrderStatus::Processing, $after->status);
        $this->assertEquals($before->total, $after->total);
        $this->assertEquals($itemBefore->qty, $itemAfter->qty);
        $this->assertEquals($itemBefore->unit_price, $itemAfter->unit_price);
        $this->assertSame($before->shippingAddress->first_name, $after->shippingAddress->first_name);
    }

    public function test_edit_page_offers_only_the_statuses_the_order_can_move_to(): void
    {
        $this->assertSame(['pending', 'new', 'processing', 'cancelled'], $this->offeredStatuses());

        $this->completeOrder();

        $this->assertSame(['completed', 'refunded'], $this->offeredStatuses());
    }

    public function test_a_completed_order_cannot_go_back_to_pending(): void
    {
        $this->completeOrder();

        $this->submitEditForm(['status' => OrderStatus::Pending->value])->assertSessionHasErrors();
        $this->postStatus(OrderStatus::Pending)->assertSessionHasErrors('status');

        $this->assertSame(OrderStatus::Completed, $this->order->fresh()->status);
    }

    public function test_cancelling_from_the_edit_page_returns_the_stock_once(): void
    {
        $this->assertSame(8, $this->stock());

        $this->submitEditForm(['status' => OrderStatus::Cancelled->value])->assertSessionHasNoErrors();
        $this->submitEditForm(['status' => OrderStatus::Cancelled->value])->assertSessionHasNoErrors();

        $this->assertSame(10, $this->stock());
        $this->assertSame(OrderStatus::Cancelled, $this->order->fresh()->status);
        $this->assertNotNull($this->order->fresh()->cancelled_at);
    }

    public function test_cancelling_through_the_status_route_returns_the_stock(): void
    {
        $this->postStatus(OrderStatus::Cancelled)->assertSessionHasNoErrors();

        $this->assertSame(10, $this->stock());
    }

    public function test_changing_a_quantity_changes_the_stock(): void
    {
        $this->submitEditForm(['items' => [['qty' => 5]]])->assertSessionHasNoErrors();
        $this->assertSame(5, $this->stock());
        $this->assertSame(5 * 100000, (int) $this->order->items()->sole()->total);

        $this->submitEditForm(['items' => [['qty' => 1]]])->assertSessionHasNoErrors();
        $this->assertSame(9, $this->stock());

        $this->submitEditForm(['items' => [['qty' => 3]], 'status' => OrderStatus::Cancelled->value])->assertSessionHasNoErrors();
        $this->assertSame(10, $this->stock());
    }

    public function test_a_quantity_above_the_stock_is_refused(): void
    {
        $this->submitEditForm(['items' => [['qty' => 11]]])->assertSessionHasErrors();

        $this->assertSame(2, $this->order->items()->sole()->qty);
        $this->assertSame(8, $this->stock());
    }

    public function test_quantities_are_fixed_once_the_goods_left_the_warehouse(): void
    {
        $this->order->update(['status' => OrderStatus::Delivering]);

        $this->submitEditForm(['items' => [['qty' => 1]]])->assertSessionHasErrors();

        $this->assertSame(2, $this->order->items()->sole()->qty);
        $this->assertSame(8, $this->stock());
    }

    public function test_an_order_stays_completed_until_its_whole_total_is_refunded(): void
    {
        $this->completeOrder();

        $this->submitEditForm([
            'status' => OrderStatus::Refunded->value,
            'refund_type' => RefundType::Partial->value,
            'refund_amount' => 50000,
        ])->assertSessionHasNoErrors();
        $this->assertSame(50000, (int) $this->order->refunds()->sum('amount'));
        $this->assertSame(OrderStatus::Completed, $this->order->fresh()->status);

        $this->refundFromEditForm();
        $this->assertSame((int) $this->order->total, (int) $this->order->refunds()->sum('amount'));
        $this->assertSame(OrderStatus::Refunded, $this->order->fresh()->status);
    }

    public function test_an_order_that_is_not_completed_cannot_be_refunded(): void
    {
        $this->submitEditForm([
            'status' => OrderStatus::Refunded->value,
            'refund_type' => RefundType::Full->value,
        ])->assertSessionHasErrors();

        $this->assertSame(0, $this->order->refunds()->count());
        $this->assertSame(OrderStatus::Pending, $this->order->fresh()->status);
    }

    public function test_refunding_a_paid_order_reverses_its_payment(): void
    {
        $this->completeOrder();
        $total = (int) $this->order->total;
        $this->order->payments()->create(['method' => PaymentMethod::Cod, 'amount' => $total, 'status' => 'paid', 'currency' => 'VND']);

        $this->refundFromEditForm();

        $this->assertSame($total, (int) $this->order->refunds()->sole()->amount);
        $this->assertSame(OrderStatus::Refunded, $this->order->fresh()->status);
        $this->assertSame(0, (int) $this->order->payments()->sum('amount'));
    }

    public function test_refunding_an_order_without_a_payment_records_only_the_refund(): void
    {
        $this->completeOrder();

        $this->refundFromEditForm();

        $this->assertSame((int) $this->order->total, (int) $this->order->refunds()->sole()->amount);
        $this->assertSame(OrderStatus::Refunded, $this->order->fresh()->status);
        $this->assertSame(0, $this->order->payments()->count());
    }

    private function completeOrder(): void
    {
        $this->order->update(['status' => OrderStatus::Completed]);
    }

    private function stock(): int
    {
        return (int) DB::table('shop_product_inventory_stocks')
            ->where('shop_product_id', $this->order->items()->sole()->shop_product_id)
            ->sum('stock_quantity');
    }

    /**
     * @return list<string>
     */
    private function offeredStatuses(): array
    {
        $options = $this->xpath($this->openEditPage()->assertOk()->getContent())->query('//select[@name="status"]/option');

        return array_map(fn ($option) => $option->getAttribute('value'), iterator_to_array($options));
    }

    private function postStatus(OrderStatus $status): TestResponse
    {
        return $this->actingAs($this->superAdmin)
            ->post(route('admin.orders.status', $this->order->id), ['status' => $status->value]);
    }

    private function refundFromEditForm(): void
    {
        $this->submitEditForm([
            'status' => OrderStatus::Refunded->value,
            'refund_type' => RefundType::Full->value,
            'refund_reason' => 'Wrong item delivered',
        ])->assertRedirect(route('admin.orders.show', $this->order->id))->assertSessionHasNoErrors();
    }

    private function openEditPage(): TestResponse
    {
        return $this->actingAs($this->superAdmin)->get(route('admin.orders.edit', $this->order->id));
    }

    /**
     * Submits the values the page renders, the way a browser does, with the given changes.
     */
    private function submitEditForm(array $changes): TestResponse
    {
        $fields = $this->formFields($this->openEditPage()->assertOk()->getContent());

        return $this->actingAs($this->superAdmin)
            ->post(route('admin.orders.update', $this->order->id), array_replace_recursive($fields, $changes));
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        $document->loadHTML('<?xml encoding="utf-8">' . $html, LIBXML_NOERROR);

        return new DOMXPath($document);
    }

    private function formFields(string $html): array
    {
        $xpath = $this->xpath($html);

        $pairs = [];
        foreach ($xpath->query('//form[@id="order-edit-form"]//*[@name]') as $field) {
            $value = match ($field->nodeName) {
                'select' => ($xpath->query('.//option[@selected]', $field)->item(0)
                    ?? $xpath->query('.//option', $field)->item(0))->getAttribute('value'),
                'textarea' => $field->textContent,
                default => $field->getAttribute('value'),
            };
            $pairs[] = rawurlencode($field->getAttribute('name')) . '=' . rawurlencode($value);
        }
        parse_str(implode('&', $pairs), $fields);

        return $fields;
    }

    private function placeOrder(): Order
    {
        $product = Product::create([
            'name' => 'Order edit product',
            'slug' => 'order-edit-' . uniqid(),
            'sku' => 'OED-' . uniqid(),
            'type' => ProductType::Simple,
            'price' => 100000,
            'qty' => 10,
            'total_stock' => 10,
            'is_visible' => true,
            'apply_tax' => false,
        ]);
        $warehouse = Inventory::where('is_active', true)->first()
            ?? Inventory::create(['name' => 'Order edit', 'slug' => 'order-edit-' . uniqid(), 'location' => 'HCM', 'is_active' => true]);
        DB::table('shop_product_inventory_stocks')->insert([
            'shop_product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'stock_quantity' => 10,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $address = ['first_name' => 'Order', 'last_name' => 'Edit', 'phone' => '0900000000', 'country' => 'VN', 'street' => 'Test', 'city' => 'HCMC'];

        return app(PlaceOrderAction::class)->execute(new OrderDataDTO(
            customerId: null,
            email: 'order-edit@example.com',
            phone: '0900000000',
            shippingAddress: $address,
            billingAddress: $address,
            items: [['product_id' => $product->id, 'qty' => 2, 'price' => 100000]],
            shippingMethod: 'flat_rate',
            grandTotal: 235000,
        ));
    }
}
