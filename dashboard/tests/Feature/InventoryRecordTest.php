<?php

namespace Tests\Feature;

use App\Ecommerce\Dashboard\Services\DashboardService;
use App\Ecommerce\Inventory\Services\InventoryService;
use App\Ecommerce\Product\Contracts\ProductRepositoryInterface;
use App\Ecommerce\Workspace\Repositories\LogisticsRepositoryInterface;
use App\Models\Inventory;
use App\Models\InventoryRecord;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class InventoryRecordTest extends TestCase
{
    use DatabaseTransactions;

    private Inventory $from;

    private Inventory $to;

    protected function setUp(): void
    {
        parent::setUp();

        $this->from = $this->warehouse('A');
        $this->to = $this->warehouse('B');
    }

    // ---- Transfers --------------------------------------------------------

    public function test_transfer_moves_stock_between_warehouses(): void
    {
        $product = $this->product(5);
        $record = $this->record('TRANSFER', $product, 3, $this->to->id);

        $this->service()->processRecord($record->id);

        $this->assertSame(2, $this->stockIn($product, $this->from));
        $this->assertSame(3, $this->stockIn($product, $this->to));
        $this->assertSame(5, (int) $product->fresh()->total_stock);
        $this->assertSame('COMPLETED', $this->statusOf($record));

        $movements = DB::table('shop_inventory_movements')->where('shop_product_id', $product->id)->orderBy('id')
            ->get(['movement_type', 'warehouse_id', 'prev_stock', 'quantity_changed', 'new_stock'])
            ->map(fn ($row) => array_values((array) $row))->all();
        $this->assertEquals([
            ['transfer_out', $this->from->id, 5, -3, 2],
            ['transfer_in', $this->to->id, 0, 3, 3],
        ], $movements);
    }

    public function test_transfer_over_stock_is_rejected_and_rolled_back(): void
    {
        $enough = $this->product(5);
        $short = $this->product(2);
        $record = InventoryRecord::create(['type' => 'TRANSFER', 'status' => 'DRAFT']);
        $this->service()->replaceRecordItems($record, [
            ['shop_product_id' => $enough->id, 'warehouse_id' => $this->from->id, 'target_warehouse_id' => $this->to->id, 'quantity' => 3],
            ['shop_product_id' => $short->id, 'warehouse_id' => $this->from->id, 'target_warehouse_id' => $this->to->id, 'quantity' => 9],
        ]);

        $this->assertRejected(fn () => $this->service()->processRecord($record->id));

        $this->assertSame(5, $this->stockIn($enough, $this->from));
        $this->assertSame(0, $this->stockIn($enough, $this->to));
        $this->assertSame(2, $this->stockIn($short, $this->from));
        $this->assertSame('DRAFT', $this->statusOf($record));
    }

    public function test_transfer_needs_a_different_target_warehouse(): void
    {
        $product = $this->product(5);

        foreach ([null, $this->from->id] as $target) {
            $record = $this->record('TRANSFER', $product, 3, $target);
            $this->assertRejected(fn () => $this->service()->processRecord($record->id));
            $this->assertSame('DRAFT', $this->statusOf($record));
        }

        $this->assertSame(5, $this->stockIn($product, $this->from));
    }

    public function test_transfer_of_a_product_with_variants_is_rejected(): void
    {
        $product = $this->product(0, type: 'variable', stocked: false);
        foreach ([4, 9] as $quantity) {
            $variant = ProductVariant::create(['product_id' => $product->id, 'sku' => 'V-' . uniqid(), 'attributes' => ['size' => $quantity], 'price' => 1000, 'qty' => $quantity, 'is_active' => true]);
            $this->stockRow($product, $this->from, $quantity, $variant->id);
        }
        $record = $this->record('TRANSFER', $product, 1, $this->to->id);

        $this->assertRejected(fn () => $this->service()->processRecord($record->id));

        $this->assertSame([4, 9], DB::table('shop_product_inventory_stocks')->where('shop_product_id', $product->id)
            ->orderBy('stock_quantity')->pluck('stock_quantity')->map(fn ($q) => (int) $q)->all());
    }

    // ---- Record status ----------------------------------------------------

    public function test_a_new_record_is_always_a_draft(): void
    {
        $this->actingAsAdmin();
        $product = $this->product(5);

        $this->post(route('admin.inventory-records.store'), $this->form('IN', $product, 7) + ['status' => 'COMPLETED'])->assertSessionHasNoErrors();
        $record = InventoryRecord::latest('id')->first();
        $this->assertSame('DRAFT', $this->statusOf($record));
        $this->assertSame(5, $this->stockIn($product, $this->from));

        $this->put(route('admin.inventory-records.update', $record->id), $this->form('IN', $product, 8) + ['status' => 'COMPLETED'])->assertSessionHasNoErrors();
        $this->assertSame('DRAFT', $this->statusOf($record));

        $this->post(route('admin.inventory-records.process', $record->id))->assertSessionHasNoErrors();
        $this->assertSame('COMPLETED', $this->statusOf($record));
        $this->assertSame(13, $this->stockIn($product, $this->from));
    }

    public function test_an_imported_record_is_always_a_draft(): void
    {
        $this->actingAsAdmin();
        $file = UploadedFile::fake()->createWithContent('records.csv', "type,status,notes\nIN,COMPLETED,csv-" . ($note = uniqid()) . "\n");

        $this->post(route('admin.inventory-records.import'), ['file' => $file])->assertSessionHasNoErrors();

        $this->assertSame('DRAFT', $this->statusOf(InventoryRecord::where('notes', 'csv-' . $note)->firstOrFail()));
    }

    public function test_a_processed_record_cannot_be_edited_deleted_or_processed_again(): void
    {
        $this->actingAsAdmin();
        $product = $this->product(5);
        $record = $this->record('IN', $product, 7);
        $this->service()->processRecord($record->id);

        $this->put(route('admin.inventory-records.update', $record->id), $this->form('OUT', $product, 1) + ['status' => 'DRAFT'])->assertSessionHasErrors('record');
        $this->delete(route('admin.inventory-records.destroy', $record->id))->assertSessionHasErrors('record');
        $this->post(route('admin.inventory-records.process', $record->id))->assertSessionHasErrors('record');
        $this->assertRejected(fn () => $this->service()->replaceRecordItems($record, []));

        $fresh = $record->fresh('items');
        $this->assertSame(['IN', 'COMPLETED'], [$fresh->getRawOriginal('type'), $fresh->getRawOriginal('status')]);
        $this->assertSame([7], $fresh->items->pluck('quantity')->map(fn ($q) => (int) $q)->all());
        $this->assertSame(12, $this->stockIn($product, $this->from));
    }

    public function test_a_draft_can_still_be_deleted(): void
    {
        $this->actingAsAdmin();
        $record = $this->record('IN', $this->product(5), 7);

        $this->delete(route('admin.inventory-records.destroy', $record->id))->assertSessionHasNoErrors();

        $this->assertNull($record->fresh());
    }

    public function test_the_form_has_no_status_box_and_a_processed_record_is_read_only(): void
    {
        $this->actingAsAdmin();
        $record = $this->record('IN', $this->product(5), 7);
        $url = route('admin.inventory-records.edit', $record->id);

        $this->get(route('admin.inventory-records.create'))->assertOk()->assertDontSee('name="status"', false);
        $this->get($url)->assertOk()->assertDontSee('name="status"', false)
            ->assertSee('form="process-record-form"', false)->assertSee('form="inventory-record-form"', false);

        $this->service()->processRecord($record->id);
        $this->get($url)->assertOk()
            ->assertDontSee('form="process-record-form"', false)->assertDontSee('form="inventory-record-form"', false);
    }

    // ---- Low-stock figures ------------------------------------------------

    public function test_low_stock_alerts_follow_the_real_stock(): void
    {
        $soldDown = $this->product(20);
        $restocked = $this->product(5);
        $this->service()->processRecord($this->record('OUT', $soldDown, 15)->id);
        $this->service()->processRecord($this->record('IN', $restocked, 20)->id);

        $alerts = app(LogisticsRepositoryInterface::class)->getLowStockAlerts()->keyBy('id');

        $this->assertSame(5, (int) $alerts->get($soldDown->id)?->stock_quantity);
        $this->assertFalse($alerts->has($restocked->id));
    }

    public function test_products_outside_warehouses_use_their_own_quantity(): void
    {
        // The product form fills only "qty" for a simple product.
        $plenty = $this->product(50, stocked: false, total: 0);
        $few = $this->product(4, stocked: false, total: 0);

        $alerts = app(LogisticsRepositoryInterface::class)->getLowStockAlerts()->keyBy('id');

        $this->assertFalse($alerts->has($plenty->id));
        $this->assertSame(4, (int) $alerts->get($few->id)?->stock_quantity);
    }

    public function test_every_low_stock_count_uses_the_real_stock(): void
    {
        $this->actingAsAdmin();
        $counts = fn (): array => [
            app(LogisticsRepositoryInterface::class)->getMetrics()['low_stock_alerts'],
            app(ProductRepositoryInterface::class)->getLowStockCount(),
            app(DashboardService::class)->getData()['lowStockProductsCount'],
        ];
        $product = $this->product(20);
        $before = $counts();

        $this->service()->processRecord($this->record('OUT', $product, 15)->id);
        Cache::flush();

        $this->assertSame(array_map(fn ($count) => $count + 1, $before), $counts());
    }

    public function test_the_logistics_page_names_the_product_in_the_alert(): void
    {
        $this->actingAsAdmin();
        $name = 'Alert product ' . uniqid();
        $this->product(3)->update(['name' => ['vi' => $name, 'en' => $name]]);

        $this->get(route('admin.workspace.show', 'logistics'))->assertOk()->assertSee("<li><strong>{$name}</strong>", false);
    }

    // ---- Helpers ----------------------------------------------------------

    private function service(): InventoryService
    {
        return app(InventoryService::class);
    }

    private function actingAsAdmin(): void
    {
        $this->actingAs(User::where('email', 'admin@admin.com')->firstOrFail());
    }

    private function warehouse(string $name): Inventory
    {
        return Inventory::create(['name' => "Test warehouse {$name}", 'slug' => 'wh-test-' . uniqid(), 'is_active' => true]);
    }

    private function product(int $quantity, string $type = 'simple', bool $stocked = true, ?int $total = null): Product
    {
        $product = Product::create(['name' => 'Test product ' . uniqid(), 'slug' => 'p-' . uniqid(), 'sku' => 'P-' . uniqid(), 'type' => $type,
            'price' => 1000, 'qty' => $quantity, 'total_stock' => $total ?? $quantity, 'security_stock' => 10, 'is_visible' => true]);
        if ($stocked) {
            $this->stockRow($product, $this->from, $quantity);
        }

        return $product;
    }

    private function stockRow(Product $product, Inventory $warehouse, int $quantity, ?int $variantId = null): void
    {
        DB::table('shop_product_inventory_stocks')->insert(['shop_product_id' => $product->id, 'warehouse_id' => $warehouse->id,
            'variant_id' => $variantId, 'stock_quantity' => $quantity, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function record(string $type, Product $product, int $quantity, ?int $target = null): InventoryRecord
    {
        $record = InventoryRecord::create(['type' => $type, 'status' => 'DRAFT']);
        $this->service()->replaceRecordItems($record, [$this->line($product, $quantity, $target)]);

        return $record;
    }

    private function line(Product $product, int $quantity, ?int $target = null): array
    {
        return ['shop_product_id' => $product->id, 'warehouse_id' => $this->from->id, 'target_warehouse_id' => $target, 'quantity' => $quantity];
    }

    private function form(string $type, Product $product, int $quantity): array
    {
        return ['type' => $type, 'items_json' => json_encode([$this->line($product, $quantity)])];
    }

    private function stockIn(Product $product, Inventory $warehouse): int
    {
        return (int) DB::table('shop_product_inventory_stocks')->where('shop_product_id', $product->id)->where('warehouse_id', $warehouse->id)->sum('stock_quantity');
    }

    private function statusOf(InventoryRecord $record): string
    {
        return $record->fresh()->getRawOriginal('status');
    }

    private function assertRejected(callable $action): void
    {
        try {
            $action();
        } catch (ValidationException $exception) {
            $this->assertStringNotContainsString('messages.', $exception->getMessage());

            return;
        }

        $this->fail('The record should have been rejected.');
    }
}
