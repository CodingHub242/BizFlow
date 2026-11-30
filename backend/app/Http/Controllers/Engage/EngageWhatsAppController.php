<?php

namespace App\Http\Controllers\Engage;

use App\Http\Controllers\Controller;
use App\Models\EngageWhatsAppAccount;
use App\Models\EngageWhatsAppNumber;
use Illuminate\Http\Request;
use App\Services\Engage\EngageWhatsAppConnectionService;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Illuminate\Support\Facades\DB;

class EngageWhatsAppController extends Controller
{
    public function accounts(Request $request)
    {
        $tenantId = $request->user()->tenant_id;

        $accounts = EngageWhatsAppAccount::query()
            ->where('tenant_id', $tenantId)
            ->with(['numbers' => function ($query) use ($tenantId) {
                $query->where('tenant_id', $tenantId);
            }])
            ->latest()
            ->paginate(20);

        return response()->json([
            'success' => true,
            'data' => $accounts,
        ]);
    }

    public function showAccount(Request $request, int $account)
    {
        $account = EngageWhatsAppAccount::query()
            ->where('tenant_id', $request->user()->tenant_id)
            ->with('numbers')
            ->findOrFail($account);

        return response()->json([
            'success' => true,
            'data' => $account,
        ]);
    }

    public function numbers(Request $request)
    {
        $numbers = EngageWhatsAppNumber::query()
            ->where('tenant_id', $request->user()->tenant_id)
            ->with('account:id,name,waba_id')
            ->latest()
            ->paginate(30);

        return response()->json([
            'success' => true,
            'data' => $numbers,
        ]);
    }

    public function setDefaultNumber(Request $request, int $number)
    {
        $tenantId = $request->user()->tenant_id;

        DB::transaction(function () use ($tenantId, $number) {
            $selectedNumber = EngageWhatsAppNumber::query()
                ->where('tenant_id', $tenantId)
                ->where('status', 'active')
                ->whereHas('account', function ($query) use ($tenantId) {
                    $query->where('tenant_id', $tenantId)
                        ->where('status', 'active');
                })
                ->lockForUpdate()
                ->findOrFail($number);

            // Only one default number per tenant.
            EngageWhatsAppNumber::query()
                ->where('tenant_id', $tenantId)
                ->update(['is_default' => false]);

            $selectedNumber->update(['is_default' => true]);
        });

        return response()->json([
            'success' => true,
            'message' => 'Default WhatsApp number updated.',
        ]);
    }

    public function updateAccountStatus(Request $request, int $account)
    {
        $validated = $request->validate([
            'status' => ['required', 'in:active,inactive'],
        ]);

        $whatsappAccount = EngageWhatsAppAccount::query()
            ->where('tenant_id', $request->user()->tenant_id)
            ->findOrFail($account);

        $whatsappAccount->update([
            'status' => $validated['status'],
        ]);

        return response()->json([
            'success' => true,
            'message' => 'WhatsApp account status updated.',
        ]);
    }

    public function updateNumberStatus(Request $request, int $number)
    {
        $validated = $request->validate([
            'status' => ['required', 'in:active,inactive'],
        ]);

        $whatsappNumber = EngageWhatsAppNumber::query()
            ->where('tenant_id', $request->user()->tenant_id)
            ->findOrFail($number);

        $whatsappNumber->update([
            'status' => $validated['status'],
            'is_default' => $validated['status'] === 'active'
                ? $whatsappNumber->is_default
                : false,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'WhatsApp number status updated.',
        ]);
    }

	
	public function connect(
	    Request $request,
	    EngageWhatsAppConnectionService $connectionService
	) {
	    $validated = $request->validate([
	        'code' => ['required', 'string', 'max:4096'],
	        'waba_id' => ['required', 'string', 'regex:/^\d+$/', 'max:50'],
	        'phone_number_id' => ['required', 'string', 'regex:/^\d+$/', 'max:50'],
	        'business_id' => ['nullable', 'string', 'regex:/^\d+$/', 'max:50'],
	    ]);
	
	    try {
	        $result = $connectionService->connect(
	            tenantId: (int) $request->user()->tenant_id,
	            userId: (int) $request->user()->id,
	            code: $validated['code'],
	            expectedWabaId: $validated['waba_id'],
	            expectedPhoneNumberId: $validated['phone_number_id'],
	        );
	
	        return response()->json([
	            'success' => true,
	            'message' => $result['webhook_subscribed']
	                ? 'WhatsApp account connected successfully.'
	                : 'WhatsApp account connected, but webhook subscription needs attention.',
	            'data' => $result['account'],
	            'webhook_subscribed' => $result['webhook_subscribed'],
	            'webhook_subscription_error' =>
	                $result['webhook_subscription_error'],
	        ]);
	
	    } catch (RuntimeException $exception) {
	        Log::warning('WhatsApp Embedded Signup connection failed.', [
	            'tenant_id' => $request->user()->tenant_id,
	            'user_id' => $request->user()->id,
	            'reason' => $exception->getMessage(),
	        ]);
	
	        return response()->json([
	            'success' => false,
	            'message' => $exception->getMessage(),
	        ], 502);
	    }
	}

}