<?php

namespace App\Http\Controllers;

use App\Models\AuditEntry;
use App\Models\BillingPlan;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class BillingPlanController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->authorizeAdministrator($request);

        return response()->json(['plans' => BillingPlan::orderBy('monthly_price_cents')->orderBy('id')->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeAdministrator($request);
        $data = $this->validatePlan($request);

        return DB::transaction(function () use ($request, $data): JsonResponse {
            $administrator = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            abort_unless($administrator->is_admin, 403);
            $this->validateFreePlan($data);
            $plan = BillingPlan::create($data)->refresh();
            AuditEntry::create(['user_id' => $administrator->id, 'action' => 'billing.plan_created', 'context' => ['plan_id' => $plan->id, 'plan' => $plan->toArray()]]);

            return response()->json($plan, 201);
        }, 3);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $this->authorizeAdministrator($request);
        $plan = BillingPlan::findOrFail($id);
        $data = $this->validatePlan($request, $plan);

        return DB::transaction(function () use ($request, $id, $data): JsonResponse {
            $administrator = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            abort_unless($administrator->is_admin, 403);
            $plan = BillingPlan::whereKey($id)->lockForUpdate()->firstOrFail();
            $previous = $plan->toArray();
            $this->validateFreePlan([...$previous, ...$data], $plan);
            $plan->update($data);
            AuditEntry::create(['user_id' => $administrator->id, 'action' => 'billing.plan_updated', 'context' => ['plan_id' => $plan->id, 'before' => $previous, 'after' => $plan->toArray()]]);

            return response()->json($plan);
        }, 3);
    }

    private function authorizeAdministrator(Request $request): void
    {
        abort_unless($request->user()?->is_admin, 403);
    }

    /** @return array<string, mixed> */
    private function validatePlan(Request $request, ?BillingPlan $plan = null): array
    {
        $presence = $plan ? 'sometimes' : 'required';

        return $request->validate([
            'code' => [$presence, 'required', 'string', 'max:60', 'regex:/^[a-z][a-z0-9_-]*$/D', Rule::unique('billing_plans', 'code')->ignore($plan?->id)],
            'name' => [$presence, 'required', 'string', 'max:100'],
            'currency' => [$presence, 'required', Rule::in(['eur', 'usd', 'gbp'])],
            'monthly_price_cents' => [$presence, 'required', 'integer', 'min:0', 'max:100000000'],
            'max_copy_pairs' => [$presence, 'required', 'integer', 'min:1', 'max:100'],
            'monthly_trade_limit' => [$plan ? 'sometimes' : 'present', 'nullable', 'integer', 'min:1', 'max:100000000'],
            'active' => ['sometimes', 'required', 'boolean'],
            'stripe_price_id' => ['sometimes', 'nullable', 'string', 'max:255', 'regex:/^price_[A-Za-z0-9_]+$/D', Rule::unique('billing_plans', 'stripe_price_id')->ignore($plan?->id)],
            'paypal_plan_id' => ['sometimes', 'nullable', 'string', 'max:255', 'regex:/^P-[A-Z0-9]+$/D', Rule::unique('billing_plans', 'paypal_plan_id')->ignore($plan?->id)],
            'bancasella_enabled' => ['sometimes', 'required', 'boolean'],
        ]);
    }

    /** @param array<string, mixed> $data */
    private function validateFreePlan(array $data, ?BillingPlan $existing = null): void
    {
        if ($existing?->code === 'free' && $data['code'] !== 'free') {
            throw ValidationException::withMessages(['code' => 'Il codice del piano Free non può essere modificato.']);
        }
        if ($data['code'] === 'free') {
            if ((int) $data['monthly_price_cents'] !== 0 || ! empty($data['stripe_price_id']) || ! empty($data['paypal_plan_id']) || ! empty($data['bancasella_enabled']) || ! (bool) ($data['active'] ?? true)) {
                throw ValidationException::withMessages(['monthly_price_cents' => 'Il piano Free deve restare gratuito e attivo, senza prezzo Stripe.']);
            }
        } elseif ((int) $data['monthly_price_cents'] < 1) {
            throw ValidationException::withMessages(['monthly_price_cents' => 'Un piano a pagamento deve avere un importo positivo.']);
        }
    }
}
