<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class MerchantIntegrationCheckController extends Controller
{
    public function wallets(Request $request)
    {
        return $request->attributes->get('merchant')->wallets()
            ->where('network', 'tron')->pluck('number')->values();
    }

    public function validateWebhook(Request $request)
    {
        $data = json_decode($request->getContent(), true);
        if (!is_array($data)) {
            return response()->json(['error' => 'Invalid JSON'], 400);
        }
        $validator = Validator::make($data, [
            'txid' => 'required|string|max:100',
            'type' => 'required|string|max:32',
            'from' => 'required|string|max:100',
            'to' => 'required|string|max:100',
            'amount' => 'required|numeric|min:0.000001',
            'block' => 'required|integer|min:0',
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }
        return response()->json([
            'ok' => true,
            'test' => true,
            'validation_only' => true,
            'message' => 'Payload validated; no transaction or callback created.',
        ]);
    }
}
