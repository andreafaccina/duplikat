<?php

namespace Database\Factories;

use App\Models\CopyRuleTemplate;
use App\Models\User;
use App\Trading\CopyRuleSettings;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CopyRuleTemplate>
 */
class CopyRuleTemplateFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(), 'name' => fake()->unique()->words(3, true), 'multiplier_bps' => 10000,
            'fixed_volume_micros' => null, 'symbols' => ['EURUSD', 'GBPUSD'], 'opening_policy' => null,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (CopyRuleTemplate $template): void {
            $settings = app(CopyRuleSettings::class);
            $canonical = $settings->canonical(['multiplier_bps' => $template->multiplier_bps, 'fixed_volume_micros' => $template->fixed_volume_micros,
                'symbols' => $template->symbols, 'opening_policy' => $template->opening_policy, 'risk_policy' => $template->risk_policy]);
            $name = trim($template->name);
            $template->forceFill(['name' => $name, 'name_key' => hash('sha256', mb_strtolower($name)), 'settings_hash' => $settings->fingerprint($canonical), ...$canonical]);
        });
    }
}
