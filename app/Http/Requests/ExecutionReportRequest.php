<?php

namespace App\Http\Requests;

use App\Services\ExecutionReports;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Pagination\Cursor;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class ExecutionReportRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        $today = CarbonImmutable::now('UTC');
        $defaults = ['source' => 'paper', 'date_from' => $today->startOfMonth()->toDateString(), 'date_to' => $today->toDateString()];
        foreach ($defaults as $key => $value) {
            if (! $this->has($key)) {
                $this->merge([$key => $value]);
            }
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<mixed>>
     */
    public function rules(): array
    {
        $source = is_string($this->input('source')) ? $this->input('source') : '';

        return [
            'source' => ['required', 'string', Rule::in(['paper', 'terminals', 'ctrader'])],
            'date_from' => ['required', 'string', 'date_format:Y-m-d'],
            'date_to' => ['required', 'string', 'date_format:Y-m-d', 'before_or_equal:9999-12-30'],
            'status' => ['nullable', 'string', Rule::in(ExecutionReports::statuses($source))],
            'cursor' => $this->routeIs('execution-reports.export', 'report-exports.store') ? ['prohibited'] : ['sometimes', 'string', 'max:2048'],
            ...($this->routeIs('report-exports.store') ? ['idempotency_key' => ['required', 'uuid']] : []),
        ];
    }

    /** @return list<callable> */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if (! $validator->errors()->hasAny(['date_from', 'date_to'])) {
                    $start = CarbonImmutable::parse($this->input('date_from'), 'UTC');
                    $end = CarbonImmutable::parse($this->input('date_to'), 'UTC');
                    if ($end->lt($start) || $end->gt($start->addDays(30))) {
                        $validator->errors()->add('date_to', 'Scegli un periodo ordinato di massimo 31 giorni, estremi inclusi.');
                    }
                }
                if (! $validator->errors()->has('cursor') && $this->has('cursor') && $this->reportCursor() === null) {
                    $validator->errors()->add('cursor', 'Il cursore del report non è valido.');
                }
            },
        ];
    }

    /** @return array{source: string, date_from: string, date_to: string, status: ?string} */
    public function filters(): array
    {
        return ['source' => $this->validated('source'), 'date_from' => $this->validated('date_from'),
            'date_to' => $this->validated('date_to'), 'status' => $this->validated('status')];
    }

    public function reportCursor(): ?Cursor
    {
        $encoded = $this->input('cursor');
        if (! is_string($encoded) || strlen($encoded) > 2048 || preg_match('/^[A-Za-z0-9_-]+$/D', $encoded) !== 1) {
            return null;
        }
        $cursor = Cursor::fromEncoded($encoded);
        $values = $cursor?->toArray();
        if (! is_array($values) || count($values) !== 3 || ! isset($values['id'], $values['occurred_at'])
            || ($values['_pointsToNextItems'] ?? null) !== true
            || (! is_int($values['id']) && ! is_string($values['id']))
            || ! preg_match('/^[1-9][0-9]{0,18}$/D', (string) $values['id'])
            || filter_var($values['id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false
            || ! is_string($values['occurred_at'])
            || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(?:\.\d{1,6})?$/D', $values['occurred_at']) !== 1) {
            return null;
        }
        $format = str_contains($values['occurred_at'], '.') ? '!Y-m-d H:i:s.u' : '!Y-m-d H:i:s';
        $date = DateTimeImmutable::createFromFormat($format, $values['occurred_at'], new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();

        return $date !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0)) ? $cursor : null;
    }
}
