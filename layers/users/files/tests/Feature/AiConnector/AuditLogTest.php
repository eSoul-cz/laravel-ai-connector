<?php

declare(strict_types=1);

namespace Tests\Feature\AiConnector;

use App\Application\Contract\AiConnector\ToolCallAuditLog;
use App\Application\Dto\AiConnector\ToolCallRecord;
use App\Domain\AiConnector\ArgumentFingerprint;
use App\Domain\AiConnector\ConnectorLevel;
use App\Domain\AiConnector\ConnectorPrincipal;
use App\Infrastructure\Models\ConnectorToolCall;
use App\Infrastructure\Models\User;
use DateTimeInterface;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AiConnector\InteractsWithConnector;
use Tests\Support\AiConnector\ProposeProbeTool;
use Tests\TestCase;
use Throwable;

final class AuditLogTest extends TestCase
{
    use InteractsWithConnector;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('ai-connector.tools', [ProposeProbeTool::class]);
    }

    public function test_a_call_is_recorded_with_who_what_and_how_it_went(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAsConnector($admin, ConnectorLevel::Propose, 'Claude');

        $this->callConnectorTool('probe', ['text' => 'a secret page text'])->assertOk();

        $call = ConnectorToolCall::query()->firstOrFail();
        self::assertSame($admin->id, $call->user_id);
        self::assertSame(ConnectorPrincipal::provider(), $call->user_provider);
        self::assertSame($this->connectorClientId, $call->client_id);
        self::assertSame('Claude', $call->client_name);
        self::assertSame(80, strlen((string) $call->token_id));
        self::assertSame('probe', $call->tool);
        self::assertSame('propose', $call->effect->value);
        self::assertSame('succeeded', $call->status->value);
        self::assertSame(['page' => [3, 4]], $call->affected);
        self::assertNotNull($call->ip);
        self::assertGreaterThanOrEqual(0, $call->duration_ms);
    }

    public function test_the_arguments_are_never_stored_only_their_size_and_hash(): void
    {
        $this->actingAsConnector(User::factory()->create(['is_admin' => true]), ConnectorLevel::Propose);

        $this->callConnectorTool('probe', ['text' => 'a secret page text', 'blocks' => [['b' => 2, 'a' => 1]]])->assertOk();

        $fingerprint = ArgumentFingerprint::of(['text' => 'a secret page text', 'blocks' => [['a' => 1, 'b' => 2]]]);
        $call = ConnectorToolCall::query()->firstOrFail();

        self::assertSame($fingerprint->bytes, $call->argument_bytes);
        self::assertSame($fingerprint->hash, $call->argument_hash);
        self::assertSame(64, strlen($call->argument_hash));
        self::assertFalse(Schema::hasColumn('ai_connector_tool_calls', 'arguments'));
        self::assertStringNotContainsString('secret page text', json_encode($call->getAttributes(), JSON_THROW_ON_ERROR));
    }

    public function test_the_log_line_of_a_call_holds_no_arguments_either(): void
    {
        $file = storage_path('logs/ai-connector-test.log');
        @unlink($file);
        config()->set('logging.channels.ai-connector-test', ['driver' => 'single', 'path' => $file, 'level' => 'debug']);
        config()->set('ai-connector.audit.log_channel', 'ai-connector-test');
        $this->actingAsConnector(User::factory()->create(['is_admin' => true]), ConnectorLevel::Propose);

        $this->callConnectorTool('probe', ['text' => 'a secret page text'])->assertOk();

        $log = (string) file_get_contents($file);
        @unlink($file);

        self::assertStringContainsString('ai-connector.tool_call', $log);
        self::assertStringContainsString('"tool":"probe"', $log);
        self::assertStringNotContainsString('secret page text', $log);
    }

    public function test_the_same_arguments_have_the_same_hash_in_any_order(): void
    {
        self::assertSame(
            ArgumentFingerprint::of(['a' => 1, 'b' => ['x' => 1, 'y' => 2]])->hash,
            ArgumentFingerprint::of(['b' => ['y' => 2, 'x' => 1], 'a' => 1])->hash,
        );
        self::assertNotSame(ArgumentFingerprint::of(['a' => 1])->hash, ArgumentFingerprint::of(['a' => 2])->hash);
    }

    public function test_numeric_looking_keys_give_the_same_hash_in_any_order(): void
    {
        self::assertSame(
            ArgumentFingerprint::of(['1.0' => 'a', '1e0' => 'b'])->hash,
            ArgumentFingerprint::of(['1e0' => 'b', '1.0' => 'a'])->hash,
        );
    }

    public function test_a_failing_audit_write_is_reported_and_does_not_replace_the_result_of_the_tool(): void
    {
        Exceptions::fake();
        app()->instance(ToolCallAuditLog::class, new class implements ToolCallAuditLog
        {
            public function record(ToolCallRecord $record): void
            {
                throw new RuntimeException('the audit store is down');
            }
        });
        $this->actingAsConnector(User::factory()->create(['is_admin' => true]), ConnectorLevel::Propose);

        $response = $this->callConnectorTool('probe', ['text' => 'a page'])->assertOk();

        self::assertFalse($this->connectorCallFailed($response));
        self::assertSame('proposed', $response->json('result.content.0.text'));
        Exceptions::assertReported(static fn (RuntimeException $exception): bool => $exception->getMessage() === 'the audit store is down');
    }

    public function test_a_failing_report_of_a_failing_audit_write_does_not_replace_the_result_of_the_tool(): void
    {
        app()->instance(ToolCallAuditLog::class, new class implements ToolCallAuditLog
        {
            public function record(ToolCallRecord $record): void
            {
                throw new RuntimeException('the audit store is down');
            }
        });
        // The reporter itself is broken (a logger that cannot write): reporting must not escape the call.
        app()->instance(ExceptionHandler::class, new class implements ExceptionHandler
        {
            public function report(Throwable $e): void
            {
                throw new RuntimeException('the logger is down');
            }

            public function shouldReport(Throwable $e): bool
            {
                return true;
            }

            public function render($request, Throwable $e): Response
            {
                return new Response('', 500);
            }

            public function renderForConsole($output, Throwable $e): void {}
        });
        $this->actingAsConnector(User::factory()->create(['is_admin' => true]), ConnectorLevel::Propose);

        $response = $this->callConnectorTool('probe', ['text' => 'a page'])->assertOk();

        self::assertFalse($this->connectorCallFailed($response));
        self::assertSame('proposed', $response->json('result.content.0.text'));
    }

    public function test_a_refused_call_is_recorded_too(): void
    {
        $this->actingAsConnector(User::factory()->create(['is_admin' => true]), ConnectorLevel::Read);

        $this->callConnectorTool('probe')->assertOk();

        $call = ConnectorToolCall::query()->firstOrFail();
        self::assertSame('denied', $call->status->value);
        self::assertSame('read_only', $call->detail);
    }

    public function test_rows_older_than_90_days_are_pruned_and_the_rest_stays(): void
    {
        $old = ConnectorToolCall::query()->create($this->row(now()->subDays(91)));
        $recent = ConnectorToolCall::query()->create($this->row(now()->subDays(89)));

        self::assertSame(0, Artisan::call('ai-connector:prune-audit'));

        $this->assertModelMissing($old);
        $this->assertModelExists($recent);
    }

    public function test_the_retention_can_be_given_on_the_command_line(): void
    {
        $row = ConnectorToolCall::query()->create($this->row(now()->subDays(10)));

        self::assertSame(0, Artisan::call('ai-connector:prune-audit', ['--days' => 7]));

        $this->assertModelMissing($row);
    }

    public function test_a_retention_that_is_not_a_whole_number_of_days_deletes_nothing(): void
    {
        $row = ConnectorToolCall::query()->create($this->row(now()->subDays(10)));
        $failures = [];

        foreach (['0', '-3', 'abc', '', '1.5'] as $days) {
            if (Artisan::call('ai-connector:prune-audit', ['--days' => $days]) !== 1) {
                $failures[] = $days;
            }
        }

        self::assertSame([], $failures, 'These values must be refused.');
        $this->assertModelExists($row);
    }

    public function test_the_pruning_is_scheduled_daily(): void
    {
        $commands = collect(app(Schedule::class)->events())->map(static fn ($event): string => (string) $event->command);

        self::assertTrue($commands->contains(static fn (string $command): bool => str_contains($command, 'ai-connector:prune-audit')));
    }

    /** @return array<string, mixed> */
    private function row(DateTimeInterface $calledAt): array
    {
        return [
            'tool' => 'whoami',
            'effect' => 'read',
            'status' => 'succeeded',
            'argument_bytes' => 2,
            'argument_hash' => hash('sha256', '{}'),
            'duration_ms' => 1,
            'called_at' => $calledAt,
        ];
    }
}
