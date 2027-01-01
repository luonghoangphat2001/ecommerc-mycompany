<?php

namespace Tests\Feature;

use App\Ecommerce\Department\Enums\AgentStatus;
use App\Ecommerce\Department\Enums\RiskLevelThreshold;
use App\Ecommerce\Workspace\Repositories\LogisticsRepositoryInterface;
use App\Models\Department;
use App\Models\DepartmentAgent;
use App\Models\DepartmentPurchaseOrder;
use App\Models\Inventory;
use App\Models\Product;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class AgentLogisticsApiTest extends TestCase
{
    use DatabaseTransactions;

    private const BASE = '/api/v1/storefront/agents';

    private const DRAFT = ['supplier_name' => 'NCC1', 'total_amount' => 150000, 'expected_delivery_date' => '2027-01-05'];

    private array $agentHeaders;

    protected function setUp(): void
    {
        parent::setUp();

        $department = Department::query()->firstOrCreate(
            ['code' => 'logistics'],
            ['name' => 'Logistics', 'risk_level_threshold' => RiskLevelThreshold::MEDIUM, 'is_active' => true],
        );
        $token = Str::random(40);
        $code = 'agent-test-' . Str::lower(Str::random(8));
        DepartmentAgent::query()->forceCreate([
            'department_id' => $department->id,
            'agent_code' => $code,
            'name' => 'Test agent',
            'status' => AgentStatus::ACTIVE,
            'api_token_hash' => Hash::make($token),
        ]);
        $this->agentHeaders = ['Authorization' => "Bearer {$token}", 'X-Agent-Code' => $code];
    }

    // ---- Stock of one product ---------------------------------------------

    public function test_reads_the_stock_kept_in_warehouses(): void
    {
        $product = $this->product(['security_stock' => 10, 'cost' => 25000, 'qty' => 100]);
        $this->stock($product, 3);
        $this->stock($product, 1);

        $this->withHeaders($this->agentHeaders)->getJson(self::BASE . "/inventory/{$product->id}")
            ->assertOk()
            ->assertJsonPath('data.product_id', $product->id)
            ->assertJsonPath('data.qty', 4)
            ->assertJsonPath('data.security_stock', 10)
            ->assertJsonPath('data.unit_cost', 25000);
    }

    public function test_a_product_without_cost_reports_null_instead_of_zero(): void
    {
        $product = $this->product(['cost' => null]);

        $this->withHeaders($this->agentHeaders)->getJson(self::BASE . "/inventory/{$product->id}")
            ->assertOk()
            ->assertJsonPath('data.unit_cost', null);
    }

    public function test_unknown_product_is_not_found_and_a_token_is_required(): void
    {
        $this->withHeaders($this->agentHeaders)->getJson(self::BASE . '/inventory/999999999')->assertNotFound();
        $this->flushHeaders()->getJson(self::BASE . '/inventory/1')->assertUnauthorized();
    }

    // ---- Purchase order drafts --------------------------------------------

    public function test_creates_a_draft_and_returns_a_receipt(): void
    {
        $response = $this->postDraft('key-1')->assertCreated()
            ->assertJsonPath('idempotency_key', 'key-1')
            ->assertJsonPath('status', 'completed')
            ->assertJsonPath('resource_type', 'purchase_order_draft')
            ->assertJsonStructure(['action_id', 'resource_id', 'resource_version', 'executed_at']);

        $this->assertDatabaseHas('department_purchase_orders', [
            'id' => $response->json('resource_id'),
            'status' => 'draft',
            'supplier_name' => 'NCC1',
            'total_amount' => 150000,
        ]);
    }

    public function test_the_same_key_creates_only_one_draft(): void
    {
        $before = DepartmentPurchaseOrder::query()->count();

        $first = $this->postDraft('key-2')->assertCreated();
        $second = $this->postDraft('key-2')->assertOk()->assertHeader('Idempotency-Replayed', 'true');

        $this->assertSame($first->json(), $second->json());
        $this->assertSame($before + 1, DepartmentPurchaseOrder::query()->count());
    }

    public function test_the_same_key_with_another_body_is_refused(): void
    {
        $this->postDraft('key-3')->assertCreated();
        $this->postDraft('key-3', ['total_amount' => 1])->assertUnprocessable();

        $this->assertSame(1, DepartmentPurchaseOrder::query()->where('idempotency_key', 'key-3')->count());
    }

    public function test_invalid_requests_create_nothing(): void
    {
        $before = DepartmentPurchaseOrder::query()->count();

        $this->postDraft('')->assertUnprocessable();
        $this->postDraft('key-4', ['supplier_name' => ''])->assertUnprocessable();
        $this->postDraft('key-4', ['total_amount' => -1])->assertUnprocessable();
        $this->postDraft('key-4', ['expected_delivery_date' => '05/01/2027'])->assertUnprocessable();
        $this->flushHeaders()->postJson(self::BASE . '/purchase-orders/drafts', self::DRAFT, ['Idempotency-Key' => 'key-4'])
            ->assertUnauthorized();

        $this->assertSame($before, DepartmentPurchaseOrder::query()->count());
    }

    public function test_a_draft_does_not_count_as_an_order_in_progress(): void
    {
        $metrics = fn () => array_intersect_key(
            app(LogisticsRepositoryInterface::class)->getMetrics(),
            array_flip(['pending_pos', 'po_rate']),
        );
        $before = $metrics();

        $this->postDraft('key-5')->assertCreated();

        $this->assertSame($before, $metrics());
    }

    private function postDraft(string $key, array $changes = [])
    {
        return $this->withHeaders($this->agentHeaders + ['Idempotency-Key' => $key])
            ->postJson(self::BASE . '/purchase-orders/drafts', array_merge(self::DRAFT, $changes));
    }

    private function product(array $values): Product
    {
        $slug = 'agent-api-' . Str::lower(Str::random(8));

        return Product::query()->forceCreate(array_merge([
            'name' => $slug, 'slug' => $slug, 'sku' => Str::upper($slug), 'type' => 'simple', 'price' => 50000,
        ], $values));
    }

    private function stock(Product $product, int $quantity): void
    {
        $slug = 'agent-api-' . Str::lower(Str::random(8));
        $warehouse = Inventory::query()->forceCreate(['name' => $slug, 'slug' => $slug, 'is_active' => true]);
        DB::table('shop_product_inventory_stocks')->insert([
            'shop_product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'stock_quantity' => $quantity,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
