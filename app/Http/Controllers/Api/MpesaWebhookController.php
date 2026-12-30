<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\MpesaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MpesaWebhookController extends Controller
{
    public function __construct(private readonly MpesaService $mpesa) {}

    /**
     * Daraja STK callback — unauthenticated by design (Safaricom calls
     * it). Always 200 so Daraja doesn't retry; settlement is idempotent
     * on checkout_request_id + pending status.
     */
    public function __invoke(Request $request): JsonResponse
    {
        $result = $this->mpesa->handleCallback($request->all());

        return response()->json([
            'ResultCode' => 0,
            'ResultDesc' => $result['settled'] ? 'Accepted' : 'Ignored',
        ]);
    }
}
