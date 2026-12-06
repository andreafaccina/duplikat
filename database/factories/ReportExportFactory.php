<?php

namespace Database\Factories;

use App\Models\ReportExport;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<ReportExport>
 */
class ReportExportFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(), 'request_key' => (string) Str::uuid(), 'payload_hash' => hash('sha256', 'factory-export'),
            'source' => 'paper', 'filters' => ['source' => 'paper', 'date_from' => now('UTC')->startOfMonth()->toDateString(), 'date_to' => now('UTC')->toDateString(), 'status' => null],
            'watermark' => 0, 'status' => 'pending', 'generation' => 1, 'run_token' => (string) Str::uuid(),
            'disk' => 'report_exports', 'file_key' => 'exports/'.Str::uuid().'.csv',
            'rows' => 0, 'bytes' => 0, 'expires_at' => now()->addDay(),
        ];
    }
}
