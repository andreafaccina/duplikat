<?php

namespace App\Services;

use App\Models\AuditEntry;
use App\Models\CopyRuleTemplate;
use App\Models\User;
use App\Trading\CopyRuleSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RuleTemplates
{
    public const int LIMIT = 20;

    public function __construct(private CopyRuleSettings $settings) {}

    /** @return array{data: list<array<string, mixed>>, limit: int} */
    public function list(int $userId): array
    {
        return ['data' => CopyRuleTemplate::where('user_id', $userId)->orderBy('name')->orderBy('id')->limit(self::LIMIT)
            ->get()->map(fn (CopyRuleTemplate $template): array => $this->dto($template))->all(), 'limit' => self::LIMIT];
    }

    /**
     * @param  array<string, mixed>  $data  Validated template name and portable settings.
     * @return array{template: array<string, mixed>, replayed: bool}
     */
    public function create(int $userId, array $data): array
    {
        $name = trim($data['name']);
        $nameKey = hash('sha256', mb_strtolower($name));
        $settings = $this->settings->canonical($data);
        $settingsHash = $this->settings->fingerprint($settings);

        return DB::transaction(function () use ($userId, $name, $nameKey, $settings, $settingsHash): array {
            User::whereKey($userId)->lockForUpdate()->firstOrFail();
            $existing = CopyRuleTemplate::where('user_id', $userId)->where('name_key', $nameKey)->lockForUpdate()->first();
            if ($existing) {
                if (! hash_equals($existing->settings_hash, $settingsHash)) {
                    throw ValidationException::withMessages(['name' => 'Hai già un modello con questo nome e impostazioni diverse. Scegli un altro nome.']);
                }

                return ['template' => $this->dto($existing), 'replayed' => true];
            }
            if (CopyRuleTemplate::where('user_id', $userId)->limit(self::LIMIT)->lockForUpdate()->get(['id'])->count() >= self::LIMIT) {
                throw ValidationException::withMessages(['templates' => 'Puoi salvare fino a 20 modelli personali. Elimina un modello prima di aggiungerne un altro.']);
            }
            $template = new CopyRuleTemplate(['user_id' => $userId, 'name' => $name, ...$settings]);
            $template->forceFill(['name_key' => $nameKey, 'settings_hash' => $settingsHash])->save();
            AuditEntry::create(['user_id' => $userId, 'action' => 'rule_template.created', 'context' => ['template_id' => $template->id]]);

            return ['template' => $this->dto($template), 'replayed' => false];
        }, 3);
    }

    public function delete(int $userId, int $id): void
    {
        DB::transaction(function () use ($userId, $id): void {
            User::whereKey($userId)->lockForUpdate()->firstOrFail();
            $template = CopyRuleTemplate::where('user_id', $userId)->lockForUpdate()->findOrFail($id);
            $template->delete();
            AuditEntry::create(['user_id' => $userId, 'action' => 'rule_template.deleted', 'context' => ['template_id' => $id]]);
        }, 3);
    }

    /** @return array{id: int, name: string, multiplier_bps: int, fixed_volume_micros: int|null, symbols: list<string>, opening_policy: array|null, created_at: string|null} */
    private function dto(CopyRuleTemplate $template): array
    {
        return ['id' => $template->id, 'name' => $template->name, ...$this->settings->canonical([
            'multiplier_bps' => $template->multiplier_bps, 'fixed_volume_micros' => $template->fixed_volume_micros,
            'symbols' => $template->symbols, 'opening_policy' => $template->opening_policy, 'risk_policy' => $template->risk_policy,
        ]), 'created_at' => $template->created_at?->utc()->toISOString()];
    }
}
