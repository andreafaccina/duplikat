<?php

namespace App\Http\Controllers;

use App\Models\AuditEntry;
use App\Models\BillingProviderSetting;
use App\Models\User;
use App\Services\Billing\ProviderRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BillingProviderController extends Controller
{
    public function index(Request $request, ProviderRegistry $providers): JsonResponse
    {
        abort_unless($request->user()?->is_admin, 403);

        return response()->json(['providers' => $providers->all()])->header('Cache-Control', 'no-store');
    }

    public function update(Request $request, string $code, ProviderRegistry $providers): JsonResponse
    {
        abort_unless($request->user()?->is_admin, 403);
        $data = $request->validate(['enabled' => 'required|boolean']);
        DB::transaction(function () use ($request, $data, $code): void {
            $administrator = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            abort_unless($administrator->is_admin, 403);
            $setting = BillingProviderSetting::where('code', $code)->lockForUpdate()->firstOrFail();
            $setting->update(['enabled' => (bool) $data['enabled']]);
            AuditEntry::create(['user_id' => $administrator->id, 'action' => 'billing.provider_updated', 'context' => ['provider' => $code, 'enabled' => $setting->enabled]]);
        }, 3);

        return response()->json($providers->get($code))->header('Cache-Control', 'no-store');
    }
}
