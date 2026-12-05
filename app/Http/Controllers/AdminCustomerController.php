<?php

namespace App\Http\Controllers;

use App\Services\AdminCustomers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Validation\ValidationException;

class AdminCustomerController extends Controller
{
    public function index(Request $request, AdminCustomers $customers): JsonResponse
    {
        $this->authorizeAdministrator($request);
        if (is_string($request->input('q'))) {
            $request->merge(['q' => trim($request->input('q'))]);
        }
        $data = $request->validate(['q' => ['nullable', 'string', 'min:2', 'max:120', 'regex:/^[^\x00-\x1F\x7F]*$/u'],
            'cursor' => ['sometimes', 'string', 'max:1024']]);
        $search = ($data['q'] ?? '') === '' ? null : $data['q'];

        return response()->json($customers->page($search, $this->cursor($data['cursor'] ?? null)))->header('Cache-Control', 'no-store, private');
    }

    public function show(Request $request, int $id, AdminCustomers $customers): JsonResponse
    {
        $this->authorizeAdministrator($request);

        return response()->json($customers->detail($id))->header('Cache-Control', 'no-store, private');
    }

    public function pause(Request $request, int $id, AdminCustomers $customers): JsonResponse
    {
        $this->authorizeAdministrator($request);
        $data = $request->validate(['paused' => 'required|boolean', 'expected_version' => 'required|integer|min:0|max:4294967294',
            'reason' => ['required_if:paused,true', 'nullable', 'string', 'min:3', 'max:300']]);

        return response()->json($customers->pause($request->user()->id, $id, (bool) $data['paused'], (int) $data['expected_version'],
            $data['reason'] ?? null, $request->session()->get('auth.version')))->header('Cache-Control', 'no-store, private');
    }

    private function authorizeAdministrator(Request $request): void
    {
        abort_unless($request->user()?->is_admin, 403);
    }

    private function cursor(?string $encoded): ?Cursor
    {
        if ($encoded === null) {
            return null;
        }
        $cursor = preg_match('/^[A-Za-z0-9_-]+$/D', $encoded) === 1 ? Cursor::fromEncoded($encoded) : null;
        $values = $cursor?->toArray();
        if (! is_array($values) || count($values) !== 2 || ($values['_pointsToNextItems'] ?? null) !== true
            || (! is_int($values['id'] ?? null) && ! is_string($values['id'] ?? null))
            || preg_match('/^[1-9][0-9]{0,18}$/D', (string) $values['id']) !== 1
            || filter_var($values['id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            throw ValidationException::withMessages(['cursor' => 'Il cursore dei clienti non è valido.']);
        }

        return $cursor;
    }
}
