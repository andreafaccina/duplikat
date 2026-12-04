<?php

namespace Tests\Feature;

use App\Models\CTraderCommand;
use App\Models\TerminalCommand;
use App\Models\TradingAccount;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ExecutionReportSecurityTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('dangerousCells')]
    public function test_csv_neutralizes_formula_and_control_prefixes_without_changing_json(string $name): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T10:00:00Z'));
        $command = TerminalCommand::factory()->create(['status' => 'filled']);
        TradingAccount::whereKey($command->copy->rule->master_account_id)->update(['name' => $name]);
        $this->actingAs(User::findOrFail($command->user_id));

        $response = $this->getJson($this->url('terminals', true))->assertOk()->assertDownload('duplikat-terminals-2026-12-01-2026-12-31.csv');

        $rows = $this->csv($response->streamedContent());
        $this->assertCount(1, $rows);
        $this->assertSame("\t".$name, $rows[0]['master_name']);
        $this->getJson($this->url('terminals'))->assertOk()->assertJsonPath('data.0.master_name', $name);
    }

    public static function dangerousCells(): array
    {
        return [
            'equals' => ['=1+1'], 'space_before_formula' => ['  +SUM(1,2)'],
            'tab_before_text' => ["\tordinary text"], 'newline_before_text' => ["\r\nordinary text"],
            'bom_before_formula' => ["\u{FEFF} @SUM(1,2)"], 'fullwidth_formula' => ['＝1+1'],
            'control_before_formula' => ["\x01-123"], 'at_prefix' => ['@SUM(1,2)'],
        ];
    }

    public function test_csv_roundtrips_quotes_commas_and_newlines_as_single_cells_and_protects_symbols(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T10:00:00Z'));
        $command = TerminalCommand::factory()->create(['status' => 'filled']);
        $name = "Andréa, \"Master\"\nseconda riga";
        TradingAccount::whereKey($command->copy->rule->master_account_id)->update(['name' => $name]);
        $command->copy->update(['symbol' => '=1+2', 'target_symbol' => '＠SUM(1,2)']);

        $response = $this->actingAs(User::findOrFail($command->user_id))->getJson($this->url('terminals', true))->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Referrer-Policy', 'no-referrer');

        $rows = $this->csv($response->streamedContent());
        $this->assertCount(1, $rows);
        $this->assertCount(13, $rows[0]);
        $this->assertSame($name, $rows[0]['master_name']);
        $this->assertSame("\t=1+2", $rows[0]['source_symbol']);
        $this->assertSame("\t＠SUM(1,2)", $rows[0]['target_symbol']);
    }

    public function test_csv_and_json_exclude_payloads_broker_credentials_and_internal_errors(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T10:00:00Z'));
        $command = CTraderCommand::factory()->create(['status' => 'unknown', 'payload' => ['secret_marker' => 'PRIVATE_PAYLOAD'], 'error_code' => 'PRIVATE_ERROR']);
        $command->copy->rule->update(['symbol_mappings' => ['EURUSD' => ['master' => 'PRIVATE_MAPPING', 'follower' => 'PRIVATE_TARGET']]]);
        TradingAccount::whereKey($command->copy->rule->master_account_id)->update(['login' => 'PRIVATE_LOGIN', 'broker' => 'PRIVATE_BROKER']);
        $this->actingAs(User::findOrFail($command->user_id));

        $json = $this->getJson($this->url('ctrader'))->assertOk()->assertJsonCount(1, 'data');
        $csv = $this->getJson($this->url('ctrader', true))->assertOk()->streamedContent();

        $this->assertSame(['id', 'source', 'occurred_at', 'rule_id', 'action', 'status', 'master_name', 'follower_name', 'source_symbol', 'target_symbol', 'side', 'volume', 'volume_unit'], array_keys($json->json('data.0')));
        foreach (['PRIVATE_PAYLOAD', 'PRIVATE_ERROR', 'PRIVATE_MAPPING', 'PRIVATE_TARGET', 'PRIVATE_LOGIN', 'PRIVATE_BROKER', 'payload', 'broker_account_id', 'lease_owner', 'access_token', 'refresh_token'] as $private) {
            $this->assertStringNotContainsString($private, $json->getContent());
            $this->assertStringNotContainsString($private, $csv);
        }
    }

    #[DataProvider('foreignParents')]
    public function test_inconsistent_related_owners_are_excluded_from_json_and_csv(string $source, string $parent): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T10:00:00Z'));
        $command = $source === 'terminals' ? TerminalCommand::factory()->create(['status' => 'filled']) : CTraderCommand::factory()->create(['status' => 'filled']);
        $owner = User::findOrFail($command->user_id);
        $foreign = User::factory()->create();
        $copy = $command->copy;
        if ($parent === 'copy') {
            $copy->update(['user_id' => $foreign->id]);
        } elseif ($parent === 'rule') {
            $copy->rule->update(['user_id' => $foreign->id]);
        } else {
            TradingAccount::whereKey($parent === 'master' ? $copy->rule->master_account_id : $copy->rule->follower_account_id)->update(['user_id' => $foreign->id]);
        }
        $this->actingAs($owner);

        $this->getJson($this->url($source))->assertOk()->assertJsonPath('data', []);
        $csv = $this->getJson($this->url($source, true))->assertOk()->streamedContent();

        $this->assertSame([], $this->csv($csv));
    }

    public static function foreignParents(): array
    {
        return [
            'terminal_copy' => ['terminals', 'copy'], 'terminal_rule' => ['terminals', 'rule'],
            'terminal_master' => ['terminals', 'master'], 'terminal_follower' => ['terminals', 'follower'],
            'ctrader_copy' => ['ctrader', 'copy'], 'ctrader_rule' => ['ctrader', 'rule'],
            'ctrader_master' => ['ctrader', 'master'], 'ctrader_follower' => ['ctrader', 'follower'],
        ];
    }

    public function test_export_allows_10000_records_and_refuses_10001_before_download_headers(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T10:00:00Z'));
        $command = TerminalCommand::factory()->create(['status' => 'filled']);
        $this->duplicate($command, 9999);
        $this->actingAs(User::findOrFail($command->user_id));

        $response = $this->getJson($this->url('terminals', true))->assertOk();

        $this->assertCount(10000, $this->csv($response->streamedContent()));
        $this->duplicate($command, 1);
        $this->getJson($this->url('terminals', true))->assertUnprocessable()->assertJsonValidationErrors('export')->assertHeaderMissing('Content-Disposition');
    }

    public function test_export_rate_limit_is_per_user_and_does_not_prevent_reading_the_report(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-04T10:00:00Z'));
        $this->actingAs(User::factory()->create());

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->getJson($this->url('paper', true))->assertOk();
        }

        $this->getJson($this->url('paper', true))->assertTooManyRequests()->assertHeaderMissing('Content-Disposition');
        $this->getJson($this->url('paper'))->assertOk();
        $this->actingAs(User::factory()->create())->getJson($this->url('paper', true))->assertOk();
    }

    private function url(string $source, bool $export = false): string
    {
        return '/api/v1/execution-reports'.($export ? '/export' : '').'?'.http_build_query(['source' => $source, 'date_from' => '2026-12-01', 'date_to' => '2026-12-31']);
    }

    /** @return list<array<string, string|null>> */
    private function csv(string $content): array
    {
        $this->assertSame("\xEF\xBB\xBF", substr($content, 0, 3));
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, substr($content, 3));
        rewind($stream);
        $header = fgetcsv($stream, escape: '');
        $rows = [];
        while (($cells = fgetcsv($stream, escape: '')) !== false) {
            $rows[] = array_combine($header, $cells);
        }
        fclose($stream);

        return $rows;
    }

    private function duplicate(TerminalCommand $command, int $count): void
    {
        $attributes = $command->fresh()->getRawOriginal();
        unset($attributes['id']);
        $batch = [];
        for ($index = 0; $index < $count; $index++) {
            $batch[] = [...$attributes, 'command_id' => (string) Str::uuid()];
            if (count($batch) === 200) {
                DB::table('terminal_commands')->insert($batch);
                $batch = [];
            }
        }
        if ($batch !== []) {
            DB::table('terminal_commands')->insert($batch);
        }
    }
}
