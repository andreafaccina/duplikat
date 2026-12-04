<?php

namespace App\Http\Controllers;

use App\Models\AuditEntry;
use App\Models\User;
use App\Services\OperationalAlertDelivery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AlertPreferenceController extends Controller
{
    public function index(Request $request, OperationalAlertDelivery $delivery): JsonResponse
    {
        return response()->json($this->preferences($request->user(), $delivery));
    }

    public function update(Request $request, OperationalAlertDelivery $delivery): JsonResponse
    {
        $data = $request->validate(['email_enabled' => 'required|boolean', 'email_min_severity' => ['required', Rule::in(['warning', 'critical'])]]);
        $user = DB::transaction(function () use ($request, $data, $delivery): User {
            $user = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            if ($data['email_enabled'] && ! $user->hasVerifiedEmail()) {
                throw ValidationException::withMessages(['email_enabled' => 'Conferma prima il tuo indirizzo email.']);
            }
            if ($data['email_enabled'] && ! $delivery->available()) {
                throw ValidationException::withMessages(['email_enabled' => 'Il servizio email per gli avvisi operativi non è attivo.']);
            }
            $user->forceFill(['operational_email_enabled' => (bool) $data['email_enabled'], 'operational_email_min_severity' => $data['email_min_severity']]);
            if ($user->isDirty()) {
                $user->save();
                AuditEntry::create(['user_id' => $user->id, 'action' => 'alerts.preferences_updated', 'context' => [
                    'email_enabled' => $user->operational_email_enabled, 'email_min_severity' => $user->operational_email_min_severity,
                ]]);
            }

            return $user;
        }, 3);

        return response()->json($this->preferences($user, $delivery));
    }

    /** @return array{email_enabled: bool, email_min_severity: string, email_available: bool} */
    private function preferences(User $user, OperationalAlertDelivery $delivery): array
    {
        return ['email_enabled' => $user->operational_email_enabled, 'email_min_severity' => $user->operational_email_min_severity, 'email_available' => $delivery->available()];
    }
}
