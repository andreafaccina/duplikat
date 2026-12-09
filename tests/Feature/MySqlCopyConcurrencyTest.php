<?php

namespace Tests\Feature;

use App\Http\Controllers\TradingController;
use App\Jobs\ProcessCopyExecution;
use App\Models\AuditEntry;
use App\Models\BillingPlan;
use App\Models\CopyExecution;
use App\Models\CopyRule;
use App\Models\CopyRuleTemplate;
use App\Models\TerminalLink;
use App\Models\TerminalSnapshot;
use App\Models\TradingAccount;
use App\Models\User;
use App\Services\Billing\Entitlements;
use App\Services\EventIngestor;
use App\Services\ReportExports;
use App\Services\RuleTemplates;
use App\Trading\PaperAdapter;
use App\Trading\Terminal\TerminalCoordinator;
use App\Trading\Terminal\TerminalDelivery;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\TestCase;
use Throwable;

#[Group('mysql-concurrency')]
class MySqlCopyConcurrencyTest extends TestCase
{
    private bool $ownsTestSchema = false;

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('DUPLIKAT_MYSQL_CONCURRENCY') !== '1' || DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Requires the explicit isolated MySQL concurrency test run.');
        }
        $database = DB::connection()->getDatabaseName();
        if (! app()->environment('testing') || preg_match('/^duplikat_(?:test|concurrency)(?:_[a-z0-9]+)?$/D', $database) !== 1) {
            throw new RuntimeException('Concurrency tests require an isolated duplikat test database.');
        }
        $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
        $this->ownsTestSchema = true;
        Schema::create('test_concurrency_barriers', function (Blueprint $table): void {
            $table->string('scenario', 36);
            $table->string('actor', 16);
            $table->primary(['scenario', 'actor']);
        });
        $this->travelTo(CarbonImmutable::parse('2026-12-06T12:00:00Z'));
    }

    protected function tearDown(): void
    {
        try {
            if ($this->ownsTestSchema) {
                $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
                RefreshDatabaseState::$migrated = false;
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_parallel_openings_cannot_exceed_one_follower_position(): void
    {
        [$owner, $first, $second] = $this->paperExecutions(1);

        $results = $this->contend($owner->id, 'paper', $first->id, $second->id);

        $this->assertSame(['rejected', 'simulated'], $this->statuses($results));
        $this->assertDatabaseCount('paper_positions', 1);
        $this->assertDatabaseHas('copy_executions', ['status' => 'rejected', 'reason' => 'max_open_positions_exceeded']);
        $this->assertDatabaseCount('billing_usages', 1);
    }

    public function test_parallel_netting_planning_and_claims_dispatch_one_command_and_reserve_one_trade(): void
    {
        $owner = User::factory()->create();
        $master = TerminalLink::factory()->online()->create(['user_id' => $owner->id]);
        $follower = TerminalLink::factory()->online()->create(['user_id' => $owner->id]);
        $follower->account->update(['account_type' => 'NETTED']);
        TerminalSnapshot::factory()->create(['terminal_link_id' => $master->id, 'positions' => [
            ['position_ref' => 'concurrent-source', 'ticket' => '7001', 'symbol' => 'EURUSD', 'side' => 'buy', 'volume_micros' => 100000,
                'opened_at' => now()->subSecond()->getTimestampMs(), 'stop_loss' => '0', 'take_profit' => '0', 'magic' => 0, 'comment' => ''],
        ]]);
        TerminalSnapshot::factory()->create(['terminal_link_id' => $follower->id,
            'account_state' => ['demo' => true, 'hedged' => false, 'connected' => true, 'trade_allowed' => true, 'currency' => 'EUR'],
            'netting_proof' => ['version' => 1, 'complete' => true, 'from_ms' => now()->subDay()->getTimestampMs(),
                'to_ms' => now()->getTimestampMs(), 'pending_symbols' => [], 'deals' => []]]);
        CopyRule::create(['user_id' => $owner->id, 'master_account_id' => $master->trading_account_id,
            'follower_account_id' => $follower->trading_account_id, 'symbols' => ['EURUSD'], 'multiplier_bps' => 10000, 'created_at' => now()->subSeconds(5)]);
        $results = $this->contend($owner->id, 'netting_claim', $follower->id, $follower->id);
        $this->assertSame(['dispatched', 'idle'], $this->statuses($results));
        $this->assertDatabaseCount('terminal_netting_ledgers', 1);
        $this->assertDatabaseCount('terminal_netting_commands', 1);
        $this->assertDatabaseHas('terminal_netting_commands', ['status' => 'dispatched']);
        $this->assertDatabaseHas('billing_usage_periods', ['user_id' => $owner->id, 'reserved_count' => 1, 'consumed_count' => 0]);
    }

    public function test_parallel_openings_cannot_consume_the_last_monthly_trade_twice(): void
    {
        BillingPlan::where('code', 'free')->update(['monthly_trade_limit' => 1]);
        [$owner, $first, $second] = $this->paperExecutions(null);

        $results = $this->contend($owner->id, 'paper', $first->id, $second->id);

        $this->assertSame(['rejected', 'simulated'], $this->statuses($results));
        $this->assertDatabaseHas('copy_executions', ['status' => 'rejected', 'reason' => 'billing_trade_limit']);
        $this->assertDatabaseCount('paper_positions', 1);
        $this->assertDatabaseCount('billing_usages', 1);
        $this->assertDatabaseHas('billing_usage_periods', ['user_id' => $owner->id, 'consumed_count' => 1, 'reserved_count' => 0]);
    }

    public function test_parallel_buy_and_sell_openings_cannot_exceed_one_symbol_exposure(): void
    {
        [$owner, $first, $second] = $this->paperExecutions(null, 100000);

        $results = $this->contend($owner->id, 'paper', $first->id, $second->id);

        $this->assertSame(['rejected', 'simulated'], $this->statuses($results));
        $this->assertDatabaseCount('paper_positions', 1);
        $this->assertDatabaseHas('paper_positions', ['symbol' => 'EURUSD', 'volume_micros' => 100000]);
        $this->assertDatabaseHas('copy_executions', ['status' => 'rejected', 'reason' => 'max_symbol_exposure_exceeded']);
        $this->assertDatabaseCount('billing_usages', 1);
        $this->assertDatabaseHas('billing_usage_periods', ['user_id' => $owner->id, 'consumed_count' => 1, 'reserved_count' => 0]);
    }

    public function test_parallel_openings_on_different_symbols_have_independent_exposure_budgets(): void
    {
        [$owner, $first, $second] = $this->paperExecutions(null, 100000, true);

        $results = $this->contend($owner->id, 'paper', $first->id, $second->id);

        $this->assertSame(['simulated', 'simulated'], $this->statuses($results));
        $this->assertDatabaseCount('paper_positions', 2);
        $this->assertDatabaseHas('paper_positions', ['symbol' => 'EURUSD', 'volume_micros' => 100000]);
        $this->assertDatabaseHas('paper_positions', ['symbol' => 'GBPUSD', 'volume_micros' => 100000]);
        $this->assertDatabaseCount('billing_usages', 2);
        $this->assertDatabaseHas('billing_usage_periods', ['user_id' => $owner->id, 'consumed_count' => 2, 'reserved_count' => 0]);
    }

    public function test_parallel_identical_export_requests_commit_one_job_and_one_audit(): void
    {
        $owner = User::factory()->create();
        $key = (string) Str::uuid();

        $results = $this->contend($owner->id, 'export', 0, 0, $key);

        $this->assertSame($results[1]['id'], $results[2]['id']);
        $replays = [$results[1]['replayed'], $results[2]['replayed']];
        sort($replays);
        $this->assertSame([false, true], $replays);
        $this->assertDatabaseCount('report_exports', 1);
        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseHas('jobs', ['queue' => 'exports']);
        $this->assertDatabaseCount('audit_entries', 1);
        $this->assertDatabaseHas('audit_entries', ['action' => 'report_export.requested']);
    }

    public function test_parallel_account_edits_with_the_same_version_cannot_overwrite_each_other(): void
    {
        $owner = User::factory()->create();
        $account = TradingAccount::create(['user_id' => $owner->id, 'name' => 'Follower', 'platform' => 'paper', 'broker' => 'Paper', 'login' => 'follower'])->refresh();

        $results = $this->contend($owner->id, 'account_config', $account->id, $account->id);

        $this->assertSame(['configuration_conflict', 'saved'], $this->statuses($results));
        $winner = collect(array_slice($results, 1))->firstWhere('status', 'saved');
        $this->assertSame($winner['value'], (int) $account->fresh()->max_order_micros);
        $this->assertSame(1, $account->fresh()->config_version);
        $this->assertDatabaseCount('audit_entries', 1);
        $this->assertSame(['max_order_micros' => $winner['value']], AuditEntry::sole()->context['changes']);
        $this->assertDatabaseHas('audit_entries', ['action' => 'account.updated']);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_parallel_rule_edits_with_the_same_version_cannot_overwrite_each_other(): void
    {
        $owner = User::factory()->create();
        $master = TradingAccount::create(['user_id' => $owner->id, 'name' => 'Master', 'platform' => 'paper', 'broker' => 'Paper', 'login' => 'master']);
        $follower = TradingAccount::create(['user_id' => $owner->id, 'name' => 'Follower', 'platform' => 'paper', 'broker' => 'Paper', 'login' => 'follower']);
        $rule = CopyRule::create(['user_id' => $owner->id, 'master_account_id' => $master->id, 'follower_account_id' => $follower->id, 'symbols' => ['EURUSD']])->refresh();

        $results = $this->contend($owner->id, 'rule_config', $rule->id, $rule->id);

        $this->assertSame(['configuration_conflict', 'saved'], $this->statuses($results));
        $winner = collect(array_slice($results, 1))->firstWhere('status', 'saved');
        $this->assertSame($winner['value'], (int) $rule->fresh()->multiplier_bps);
        $this->assertSame(1, $rule->fresh()->config_version);
        $this->assertDatabaseCount('audit_entries', 1);
        $this->assertSame(['multiplier_bps' => $winner['value']], AuditEntry::sole()->context['changes']);
        $this->assertDatabaseHas('audit_entries', ['action' => 'rule.updated']);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_parallel_template_creations_cannot_exceed_the_personal_limit(): void
    {
        $owner = User::factory()->create();
        CopyRuleTemplate::factory()->count(19)->sequence(fn (Sequence $sequence): array => ['name' => 'Seed model '.$sequence->index])->create(['user_id' => $owner->id]);

        $results = $this->contend($owner->id, 'template_cap', 0, 0);

        $this->assertSame(['created', 'template_limit'], $this->statuses($results));
        $this->assertDatabaseCount('copy_rule_templates', 20);
        $this->assertDatabaseCount('audit_entries', 1);
        $this->assertDatabaseHas('audit_entries', ['user_id' => $owner->id, 'action' => 'rule_template.created']);
        $this->assertDatabaseCount('copy_rules', 0);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('billing_usages', 0);
    }

    public function test_parallel_identical_template_requests_create_one_model_and_one_audit(): void
    {
        $owner = User::factory()->create();

        $results = $this->contend($owner->id, 'template_replay', 0, 0);

        $this->assertSame(['created', 'replayed'], $this->statuses($results));
        $this->assertSame($results[1]['id'], $results[2]['id']);
        $this->assertDatabaseCount('copy_rule_templates', 1);
        $this->assertDatabaseHas('copy_rule_templates', ['user_id' => $owner->id, 'name' => 'Concurrent template']);
        $this->assertDatabaseCount('audit_entries', 1);
        $this->assertDatabaseHas('audit_entries', ['user_id' => $owner->id, 'action' => 'rule_template.created']);
        $this->assertDatabaseCount('copy_rules', 0);
        $this->assertDatabaseCount('jobs', 0);
    }

    /** @return array{User, CopyExecution, CopyExecution} */
    private function paperExecutions(?int $cap, ?int $symbolCap = null, bool $separateSymbols = false): array
    {
        $owner = User::factory()->create();
        $master = TradingAccount::create(['user_id' => $owner->id, 'name' => 'Master', 'platform' => 'paper', 'broker' => 'Paper', 'login' => 'master'])->refresh();
        $follower = TradingAccount::create(['user_id' => $owner->id, 'name' => 'Follower', 'platform' => 'paper', 'broker' => 'Paper', 'login' => 'follower', 'max_open_positions' => $cap, 'max_symbol_exposure_micros' => $symbolCap])->refresh();
        CopyRule::create(['user_id' => $owner->id, 'master_account_id' => $master->id, 'follower_account_id' => $follower->id, 'symbols' => $separateSymbols ? ['EURUSD', 'GBPUSD'] : ['EURUSD']]);
        $executions = [];
        foreach (['left', 'right'] as $reference) {
            [$event] = app(EventIngestor::class)->ingest($owner->id, ['event_id' => (string) Str::uuid(), 'master_account_id' => $master->id,
                'position_ref' => $reference, 'kind' => 'open', 'symbol' => $separateSymbols && $reference === 'right' ? 'GBPUSD' : 'EURUSD',
                'side' => $symbolCap !== null && $reference === 'right' ? 'sell' : 'buy', 'volume_micros' => 100000]);
            $executions[] = CopyExecution::where('trade_event_id', $event->id)->sole();
        }

        return [$owner, $executions[0], $executions[1]];
    }

    /** @return array<int, array<string, mixed>> */
    private function contend(int $ownerId, string $action, int $firstId, int $secondId, string $key = ''): array
    {
        $scenario = (string) Str::uuid();
        $database = DB::connection()->getDatabaseName();
        $instant = now()->toIso8601String();
        $results = Concurrency::driver('process')->run([
            static fn (): array => self::gate($database, $scenario, $ownerId),
            static fn (): array => self::actor($database, $scenario, 'left', $action, $firstId, $ownerId, $key, $instant),
            static fn (): array => self::actor($database, $scenario, 'right', $action, $secondId, $ownerId, $key, $instant),
        ], timeout: 20);
        foreach ($results as $result) {
            $this->assertArrayNotHasKey('error', $result);
        }
        $this->assertSame('released', $results[0]['gate']);

        return $results;
    }

    /** @return array<string, mixed> */
    public static function gate(string $database, string $scenario, int $ownerId): array
    {
        try {
            self::prepareChild($database);
            DB::transaction(function () use ($scenario, $ownerId): void {
                User::whereKey($ownerId)->lockForUpdate()->firstOrFail();
                DB::connection('test_barrier')->table('test_concurrency_barriers')->insert(['scenario' => $scenario, 'actor' => 'gate']);
                self::waitFor(static fn (): bool => DB::connection('test_barrier')->table('test_concurrency_barriers')
                    ->where('scenario', $scenario)->whereIn('actor', ['left', 'right'])->count() === 2);
                usleep(100000);
            });

            return ['gate' => 'released'];
        } catch (Throwable $exception) {
            return ['error' => $exception::class];
        }
    }

    /** @return array<string, mixed> */
    public static function actor(string $database, string $scenario, string $actor, string $action, int $id, int $ownerId, string $key, string $instant): array
    {
        try {
            self::prepareChild($database);
            Date::setTestNow(CarbonImmutable::parse($instant));
            self::waitFor(static fn (): bool => DB::connection('test_barrier')->table('test_concurrency_barriers')
                ->where('scenario', $scenario)->where('actor', 'gate')->exists());
            DB::connection('test_barrier')->table('test_concurrency_barriers')->insert(['scenario' => $scenario, 'actor' => $actor]);
            if ($action === 'paper') {
                (new ProcessCopyExecution($id))->handle(app(PaperAdapter::class));
                $result = ['status' => CopyExecution::findOrFail($id)->status];
            } elseif ($action === 'netting_claim') {
                config(['terminal.netting_enabled' => true]);
                $result = DB::transaction(function () use ($ownerId, $id): array {
                    User::whereKey($ownerId)->lockForUpdate()->firstOrFail();
                    $link = TerminalLink::where('user_id', $ownerId)->lockForUpdate()->findOrFail($id);
                    app(TerminalCoordinator::class)->reconcile($ownerId);
                    $line = app(TerminalDelivery::class)->claim($link);

                    return ['status' => $line === null ? 'idle' : 'dispatched'];
                }, 3);
            } elseif (in_array($action, ['account_config', 'rule_config'], true)) {
                $result = self::editConfiguration($action, $id, $ownerId, $actor);
            } elseif (in_array($action, ['template_cap', 'template_replay'], true)) {
                $result = self::createTemplate($action, $ownerId, $actor);
            } else {
                $accepted = app(ReportExports::class)->request($ownerId, ['source' => 'paper', 'date_from' => '2026-12-01', 'date_to' => '2026-12-31', 'status' => null], $key);
                $result = ['id' => $accepted['export']['id'], 'replayed' => $accepted['replayed']];
            }
            Mail::assertNothingSent();
            Mail::assertNothingQueued();
            Http::assertNothingSent();

            return $result;
        } catch (Throwable $exception) {
            return ['error' => $exception::class];
        }
    }

    /** @return array{status: string, id?: int} */
    private static function createTemplate(string $action, int $ownerId, string $actor): array
    {
        try {
            $accepted = app(RuleTemplates::class)->create($ownerId, [
                'name' => $action === 'template_replay' ? 'Concurrent template' : 'Parallel '.$actor,
                'multiplier_bps' => 10000, 'fixed_volume_micros' => null,
                'symbols' => ['EURUSD'], 'opening_policy' => null,
            ]);
        } catch (ValidationException $exception) {
            if ($action !== 'template_cap' || ! array_key_exists('templates', $exception->errors())) {
                throw $exception;
            }

            return ['status' => 'template_limit'];
        }

        return ['status' => $accepted['replayed'] ? 'replayed' : 'created', 'id' => $accepted['template']['id']];
    }

    /** @return array{status: string, value?: int} */
    private static function editConfiguration(string $action, int $id, int $ownerId, string $actor): array
    {
        $field = $action === 'account_config' ? 'max_order_micros' : 'multiplier_bps';
        $value = $action === 'account_config' ? ($actor === 'left' ? 100000 : 200000) : ($actor === 'left' ? 5000 : 20000);
        $request = Request::create('/api/v1/'.($action === 'account_config' ? 'accounts' : 'rules').'/'.$id, 'PATCH', ['expected_version' => 0, $field => $value]);
        $request->setUserResolver(static fn (): User => User::findOrFail($ownerId));
        try {
            $controller = app(TradingController::class);
            if ($action === 'account_config') {
                $controller->updateAccount($request, $id);
            } else {
                $controller->updateRule($request, $id, app(Entitlements::class));
            }
        } catch (HttpResponseException $exception) {
            $response = $exception->getResponse();
            if ($response->getStatusCode() !== 409 || json_decode($response->getContent(), true)['code'] !== 'configuration_conflict') {
                throw $exception;
            }

            return ['status' => 'configuration_conflict'];
        }

        return ['status' => 'saved', 'value' => $value];
    }

    private static function prepareChild(string $database): void
    {
        if (! app()->environment('testing') || DB::connection()->getDriverName() !== 'mysql'
            || DB::connection()->getDatabaseName() !== $database
            || preg_match('/^duplikat_(?:test|concurrency)(?:_[a-z0-9]+)?$/D', $database) !== 1) {
            throw new RuntimeException('Concurrent child refused an unexpected database.');
        }
        config(['database.connections.test_barrier' => config('database.connections.'.config('database.default'))]);
        Http::preventStrayRequests();
        Mail::fake();
    }

    private static function waitFor(\Closure $condition): void
    {
        $deadline = hrtime(true) + 5000000000;
        do {
            if ($condition()) {
                return;
            }
            usleep(10000);
        } while (hrtime(true) < $deadline);

        throw new RuntimeException('Concurrent test barrier timed out.');
    }

    /** @param array<int, array<string, mixed>> $results
     * @return list<string>
     */
    private function statuses(array $results): array
    {
        $statuses = [$results[1]['status'], $results[2]['status']];
        sort($statuses);

        return $statuses;
    }
}
