<?php

namespace App\Http\Controllers\Api\Agent;

use App\Ecommerce\Workspace\Services\PurchaseOrderDraftService;
use App\Http\Controllers\Api\BaseApiController;
use App\Http\Requests\API\AgentPurchaseOrderDraftRequest;
use Illuminate\Http\JsonResponse;

class AgentPurchaseOrderController extends BaseApiController
{
    public function __construct(private readonly PurchaseOrderDraftService $drafts) {}

    /**
     * Create a purchase order draft. The body is the action receipt that OpenClaw expects,
     * so it is not wrapped in the usual success/data envelope.
     */
    public function storeDraft(AgentPurchaseOrderDraftRequest $request): JsonResponse
    {
        $key = $request->validated('idempotency_key');
        $draft = $this->drafts->create($key, $request->safe()->except('idempotency_key'));

        if (! $draft) {
            return $this->error('The Idempotency-Key was already used with different request parameters.', 422);
        }

        $created = $draft->wasRecentlyCreated;

        return response()->json([
            'action_id' => 'purchase_order_draft:' . $draft->id,
            'idempotency_key' => $key,
            'status' => 'completed',
            'resource_type' => 'purchase_order_draft',
            'resource_id' => (string) $draft->id,
            'resource_version' => (string) $draft->updated_at?->getTimestamp(),
            'resource_number' => $draft->po_number,
            'executed_at' => $draft->created_at?->toIso8601String(),
        ], $created ? 201 : 200, $created ? [] : ['Idempotency-Replayed' => 'true']);
    }
}
