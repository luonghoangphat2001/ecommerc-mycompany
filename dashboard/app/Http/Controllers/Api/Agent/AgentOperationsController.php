<?php

namespace App\Http\Controllers\Api\Agent;

use App\Http\Controllers\Api\BaseApiController;
use App\Models\DepartmentCustomerReview;
use App\Models\DepartmentEmployeeContract;
use App\Models\DepartmentFinancialProposal;
use App\Models\DepartmentIncident;
use App\Models\DepartmentPayroll;
use App\Models\DepartmentPurchaseOrder;
use App\Models\Inventory;
use App\Models\Order;
use App\Models\Product;
use App\Models\ShippingZone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AgentOperationsController extends BaseApiController
{
    public function inventory(Request $request): JsonResponse
    {
        $filter = strtolower((string) $request->query('filter', 'all'));
        $search = trim((string) $request->query('search', ''));
        $category = trim((string) $request->query('category', ''));
        $threshold = max(1, (int) $request->query('threshold', 10));
        $perPage = min(max((int) $request->query('per_page', 15), 1), 50);

        $query = Product::query()->with(['categories:id,name,slug']);

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('sku', 'like', "%{$search}%")
                    ->orWhere('slug', 'like', "%{$search}%");
            });
        }

        if ($category !== '') {
            $query->whereHas('categories', function ($q) use ($category) {
                $q->where('name', 'like', "%{$category}%")
                    ->orWhere('slug', 'like', "%{$category}%");
            });
        }

        $all = $query->orderBy('qty', 'asc')->get();

        $mapped = $all->map(function (Product $p) use ($threshold) {
            $stock = (int) ($p->available_stock ?? $p->qty ?? 0);
            $stockStatus = $stock <= 0 ? 'out_of_stock' : ($stock <= $threshold ? 'low_stock' : 'in_stock');

            return [
                'id' => $p->id,
                'name' => $p->name,
                'sku' => $p->sku,
                'categories' => $p->categories->pluck('name')->values()->all(),
                'price' => (float) ($p->effective_price ?? $p->price ?? 0),
                'stock' => $stock,
                'stock_status' => $stockStatus,
                'is_available' => $stock > 0,
            ];
        });

        $summary = [
            'total_products' => $mapped->count(),
            'in_stock' => $mapped->where('stock_status', 'in_stock')->count(),
            'low_stock' => $mapped->where('stock_status', 'low_stock')->count(),
            'out_of_stock' => $mapped->where('stock_status', 'out_of_stock')->count(),
            'total_units' => (int) $mapped->sum('stock'),
            'threshold' => $threshold,
        ];

        $filtered = match ($filter) {
            'out_of_stock' => $mapped->where('stock_status', 'out_of_stock')->values(),
            'low_stock' => $mapped->whereIn('stock_status', ['low_stock', 'out_of_stock'])->values(),
            'in_stock' => $mapped->where('stock_status', 'in_stock')->values(),
            default => $mapped->values(),
        };

        $warehouses = Inventory::query()
            ->select('id', 'name', 'slug', 'location', 'is_active')
            ->get();

        return $this->ok([
            'summary' => $summary,
            'filter' => $filter,
            'items' => $filtered->take($perPage)->all(),
            'warehouses' => $warehouses,
        ]);
    }

    /**
     * Stock figures of one product, as needed to decide how much to reorder.
     */
    public function inventoryItem(int $product): JsonResponse
    {
        $item = Product::query()
            ->select(['id', 'name', 'sku', 'type', 'security_stock', 'cost'])
            ->selectRaw(Product::realStockSql() . ' as real_stock')
            ->find($product);

        if (! $item) {
            return $this->notFound('Product not found.');
        }

        return $this->ok([
            'product_id' => $item->id,
            'name' => $item->name,
            'sku' => $item->sku,
            'type' => $item->type,
            'qty' => (int) $item->real_stock,
            'security_stock' => (int) $item->security_stock,
            // null means that nobody entered a cost; it must not be read as "free".
            'unit_cost' => $item->cost === null ? null : (float) $item->cost,
        ]);
    }

    public function orders(Request $request): JsonResponse
    {
        $status = trim((string) $request->query('status', ''));
        $search = trim((string) $request->query('search', ''));
        $perPage = min(max((int) $request->query('per_page', 15), 1), 50);

        $query = Order::query()->with(['user:id,name,email']);

        if ($status !== '') {
            $query->where('status', $status);
        }

        if ($search !== '') {
            $query->where('number', 'like', "%{$search}%");
        }

        $all = (clone $query)->get(['id', 'status', 'total', 'currency']);
        $byStatus = $all->groupBy(fn ($o) => (string) ($o->status instanceof \BackedEnum ? $o->status->value : $o->status))
            ->map->count()
            ->all();

        $items = $query->latest('id')
            ->limit($perPage)
            ->get()
            ->map(fn (Order $o) => [
                'id' => $o->id,
                'number' => $o->number,
                'status' => $o->status instanceof \BackedEnum ? $o->status->value : (string) $o->status,
                'total' => (float) $o->total,
                'currency' => $o->currency ?: 'VND',
                'customer' => $o->user?->name ?: 'Guest',
                'created_at' => optional($o->created_at)->toIso8601String(),
            ])
            ->all();

        return $this->ok([
            'summary' => [
                'total_orders' => $all->count(),
                'total_revenue' => (float) $all->sum('total'),
                'currency' => $all->first()?->currency ?: 'VND',
                'by_status' => $byStatus,
            ],
            'items' => $items,
        ]);
    }

    public function hrm(Request $request): JsonResponse
    {
        $section = strtolower((string) $request->query('section', 'all'));
        $month = trim((string) $request->query('month', ''));
        $perPage = min(max((int) $request->query('per_page', 15), 1), 50);

        $contractsQuery = DepartmentEmployeeContract::query()->with(['user:id,name,email', 'department:id,code,name']);
        $payrollsQuery = DepartmentPayroll::query()->with(['user:id,name,email', 'department:id,code,name']);

        if ($month !== '') {
            $payrollsQuery->where('month', 'like', "{$month}%");
        }

        $allContracts = $contractsQuery->latest('id')->get();
        $allPayrolls = $payrollsQuery->latest('id')->get();

        $summary = [
            'total_contracts' => $allContracts->count(),
            'avg_performance_score' => $allContracts->count() > 0 ? round((float) $allContracts->avg('performance_score'), 2) : 0,
            'total_payrolls' => $allPayrolls->count(),
            'total_net_salary' => (float) $allPayrolls->sum('net_salary'),
        ];

        $contracts = $section === 'payrolls' ? [] : $allContracts->take($perPage)->map(fn ($c) => [
            'id' => $c->id,
            'contract_code' => $c->contract_code,
            'employee' => $c->user?->name ?: ('User #' . $c->user_id),
            'department' => $c->department?->name ?: $c->department?->code,
            'position' => $c->position,
            'performance_score' => $c->performance_score,
            'start_date' => $c->start_date,
            'end_date' => $c->end_date,
        ])->all();

        $payrolls = $section === 'contracts' ? [] : $allPayrolls->take($perPage)->map(fn ($p) => [
            'id' => $p->id,
            'employee' => $p->user?->name ?: ('User #' . $p->user_id),
            'department' => $p->department?->name ?: $p->department?->code,
            'month' => $p->month,
            'base_salary' => (float) $p->base_salary,
            'allowance' => (float) $p->allowance,
            'net_salary' => (float) $p->net_salary,
        ])->all();

        return $this->ok([
            'summary' => $summary,
            'contracts' => $contracts,
            'payrolls' => $payrolls,
        ]);
    }

    public function finance(Request $request): JsonResponse
    {
        $status = trim((string) $request->query('status', ''));
        $urgentOnly = filter_var($request->query('urgent_only', false), FILTER_VALIDATE_BOOLEAN);
        $perPage = min(max((int) $request->query('per_page', 15), 1), 50);

        $query = DepartmentFinancialProposal::query()->with(['department:id,code,name', 'user:id,name']);

        if ($status !== '') {
            $query->where('status', $status);
        }

        if ($urgentOnly) {
            $query->where('is_urgent', true);
        }

        $all = (clone $query)->latest('id')->get();
        $byStatus = $all->groupBy('status')->map->count()->all();

        return $this->ok([
            'summary' => [
                'total_proposals' => $all->count(),
                'pending_count' => $all->where('status', 'pending')->count(),
                'urgent_count' => $all->where('is_urgent', true)->count(),
                'total_amount' => (float) $all->sum('amount'),
                'by_status' => $byStatus,
            ],
            'items' => $all->take($perPage)->map(fn ($p) => [
                'id' => $p->id,
                'title' => $p->title,
                'department' => $p->department?->name ?: $p->department?->code,
                'requester' => $p->user?->name,
                'amount' => (float) $p->amount,
                'status' => $p->status,
                'is_urgent' => (bool) $p->is_urgent,
                'created_at' => optional($p->created_at)->toIso8601String(),
            ])->all(),
        ]);
    }

    public function logistics(Request $request): JsonResponse
    {
        $status = trim((string) $request->query('status', ''));
        $search = trim((string) $request->query('search', ''));
        $perPage = min(max((int) $request->query('per_page', 15), 1), 50);

        $query = DepartmentPurchaseOrder::query()->with(['department:id,code,name']);

        if ($status !== '') {
            $query->where('status', $status);
        }

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('po_number', 'like', "%{$search}%")
                    ->orWhere('supplier_name', 'like', "%{$search}%");
            });
        }

        $all = (clone $query)->latest('id')->get();
        $byStatus = $all->groupBy('status')->map->count()->all();

        return $this->ok([
            'summary' => [
                'total_purchase_orders' => $all->count(),
                'total_amount' => (float) $all->sum('total_amount'),
                'by_status' => $byStatus,
                'shipping_zones_count' => ShippingZone::query()->count(),
            ],
            'items' => $all->take($perPage)->map(fn ($po) => [
                'id' => $po->id,
                'po_number' => $po->po_number,
                'supplier_name' => $po->supplier_name,
                'status' => $po->status,
                'total_amount' => (float) $po->total_amount,
                'expected_delivery_date' => $po->expected_delivery_date,
            ])->all(),
        ]);
    }

    public function operations(Request $request): JsonResponse
    {
        $section = strtolower((string) $request->query('section', 'all'));
        $status = trim((string) $request->query('status', ''));
        $sentiment = trim((string) $request->query('sentiment', ''));
        $perPage = min(max((int) $request->query('per_page', 15), 1), 50);

        $incidentsQuery = DepartmentIncident::query()->with(['department:id,code,name']);
        if ($status !== '') {
            $incidentsQuery->where('status', $status);
        }
        $allIncidents = $incidentsQuery->latest('id')->get();

        $reviewsQuery = DepartmentCustomerReview::query();
        if ($sentiment !== '') {
            $reviewsQuery->where('sentiment', $sentiment);
        }
        $allReviews = $reviewsQuery->latest('id')->get();

        $summary = [
            'total_incidents' => $allIncidents->count(),
            'open_incidents' => $allIncidents->whereNotIn('status', ['resolved', 'closed'])->count(),
            'total_reviews' => $allReviews->count(),
            'avg_rating' => $allReviews->count() > 0 ? round((float) $allReviews->avg('rating'), 2) : 0,
            'negative_reviews' => $allReviews->where('sentiment', 'negative')->count(),
        ];

        $incidents = $section === 'reviews' ? [] : $allIncidents->take($perPage)->map(fn ($inc) => [
            'id' => $inc->id,
            'type' => $inc->type,
            'status' => $inc->status,
            'order_id' => $inc->order_id,
            'department' => $inc->department?->name ?: $inc->department?->code,
            'description' => $inc->description,
            'created_at' => optional($inc->created_at)->toIso8601String(),
        ])->all();

        $reviews = $section === 'incidents' ? [] : $allReviews->take($perPage)->map(fn ($rev) => [
            'id' => $rev->id,
            'customer_name' => $rev->customer_name,
            'rating' => (int) $rev->rating,
            'sentiment' => $rev->sentiment,
            'content' => $rev->content,
            'replied' => ! empty($rev->reply_content),
        ])->all();

        return $this->ok([
            'summary' => $summary,
            'incidents' => $incidents,
            'reviews' => $reviews,
        ]);
    }
}
