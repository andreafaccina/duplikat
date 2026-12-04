<?php

namespace App\Http\Controllers;

use App\Models\OperationalAlert;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OperationalAlertController extends Controller
{
    private const array PublicFields = ['id', 'code', 'source', 'entity_id', 'severity', 'issue_count', 'status', 'generation',
        'first_seen_at', 'last_seen_at', 'activated_at', 'resolved_at', 'read_at'];

    public function index(Request $request): JsonResponse
    {
        $userId = $request->user()->id;
        $alerts = $this->visible($userId)->select(self::PublicFields)->orderByDesc('activated_at')->orderByDesc('id')->cursorPaginate(50);

        return response()->json([...$alerts->toArray(), 'unread_count' => $this->unreadCount($userId)]);
    }

    public function read(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['generation' => 'required|integer|min:1|max:4294967295']);
        $userId = $request->user()->id;
        $alert = DB::transaction(function () use ($id, $userId, $data): OperationalAlert {
            $alert = $this->visible($userId)->select(self::PublicFields)->whereKey($id)->lockForUpdate()->firstOrFail();
            abort_if($alert->generation !== (int) $data['generation'], 409, 'La segnalazione è cambiata. Aggiorna il centro notifiche prima di segnarla come letta.');
            if ($alert->read_at === null) {
                $alert->forceFill(['read_at' => now()])->save();
            }

            return $alert;
        }, 3);

        return response()->json(['alert' => $alert->only(self::PublicFields), 'unread_count' => $this->unreadCount($userId)]);
    }

    private function visible(int $userId): Builder
    {
        return OperationalAlert::where('user_id', $userId)->whereNotNull('activated_at');
    }

    private function unreadCount(int $userId): int
    {
        return $this->visible($userId)->whereNull('read_at')->count();
    }
}
