<?php

namespace Database\Factories;

use App\Models\TerminalLink;
use App\Models\TradingAccount;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TerminalLink>
 */
class TerminalLinkFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'platform' => 'mt5',
            'login' => (string) fake()->unique()->numberBetween(1000, 999999999),
            'server' => 'Duplikat-Test-Demo',
            'trading_account_id' => fn (array $attributes): int => TradingAccount::create([
                'user_id' => $attributes['user_id'],
                'name' => 'Terminal demo '.$attributes['login'],
                'platform' => $attributes['platform'],
                'login' => $attributes['login'],
                'broker' => $attributes['server'],
                'mode' => 'terminal_pending',
                'account_type' => 'HEDGED',
                'currency' => 'EUR',
            ])->id,
            'token_hash' => hash('sha256', 'dt_'.bin2hex(random_bytes(32))),
            'status' => 'waiting',
            'last_sequence' => 0,
        ];
    }

    public function online(): static
    {
        return $this->state(fn (): array => ['status' => 'online', 'last_seen_at' => now(), 'lease_expires_at' => now()->addSeconds(15)])
            ->afterCreating(fn (TerminalLink $link): bool => $link->account->update(['mode' => 'terminal_demo']));
    }
}
