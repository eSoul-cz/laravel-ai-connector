<?php

declare(strict_types=1);

namespace App\Infrastructure\Mcp\Tools;

use App\Application\Contract\AiConnector\ToolCallAuditLog;
use App\Application\Dto\AiConnector\ToolCallRecord;
use App\Domain\AiConnector\ArgumentFingerprint;
use App\Domain\AiConnector\ConnectorEffect;
use App\Domain\AiConnector\ConnectorPrincipal;
use App\Domain\AiConnector\Denial;
use App\Domain\AiConnector\ToolCallStatus;
use App\Infrastructure\AiConnector\ConnectorAccess;
use DateTimeImmutable;
use ESoul\LaravelAiConnector\AiConnector;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Throwable;

/**
 * The base of every tool of the AI connector (ADR-0004, Decisions 4, 8 and 11; the rules are in the guideline layer ai-connector:laravel).
 *
 * A tool declares its effect (`read` or `propose`) and implements execute(). This class does the rest, in this order, for every call:
 *
 * 1. takes the principal (any authenticatable: a customer `User`, the staff of a shop; see ConnectorPrincipalPolicy) and the connection
 *    from the `ai-connector` guard;
 * 2. refuses the call, with a reason, when the connector is off, the user is blocked, the user no longer has the ability or the
 *    connection's level does not cover the effect (read only connections cannot call a `propose` tool);
 * 3. runs execute(), which calls an Application command or query with the user and never a model, so the same policies and
 *    validation as in the admin apply (use authorizeFor() for a policy);
 * 4. writes the audit record: tool, user, connection, effect, outcome, the records touched (touched()), the size and hash of the
 *    arguments, never the arguments.
 *
 * The MCP annotations come from the effect: read only for `read`, never destructive, never open world. A tool class has a static
 * description (the `Description` attribute, never text built from the database) and returns data, not instructions.
 */
abstract class ConnectorTool extends Tool
{
    /** @var array<string, list<int|string>> */
    private array $touched = [];

    /** What the tool does. A tool that is neither a read nor a proposal does not exist. */
    abstract protected function effect(): ConnectorEffect;

    abstract protected function execute(Request $request, Authenticatable $user): Response|ResponseFactory;

    final public function handle(Request $request, ToolCallAuditLog $auditLog, ConnectorAccess $access): Response|ResponseFactory
    {
        $startedAt = new DateTimeImmutable();
        $startedMicro = microtime(true);
        $this->touched = [];
        $user = $request->user(AiConnector::GUARD);
        $token = AiConnector::accessToken($user);
        $status = ToolCallStatus::Succeeded;
        $detail = null;

        try {
            if ( ! $user instanceof Authenticatable || $token === null) {
                $status = ToolCallStatus::Denied;
                $detail = Denial::NotConnected->value;

                return Response::error(Denial::NotConnected->message());
            }

            $denial = $access->denialFor($user, $token, $this->effect());

            if ($denial instanceof Denial) {
                $status = ToolCallStatus::Denied;
                $detail = $denial->value;

                return Response::error($denial->message());
            }

            $response = $this->execute($request, $user);

            if ($this->isError($response)) {
                $status = ToolCallStatus::Failed;
            }

            return $response;
        } catch (AuthorizationException) {
            // The policy of the application said no: the assistant never does more than its user may.
            $status = ToolCallStatus::Denied;
            $detail = 'policy';

            return Response::error('You are not allowed to do this in the application.');
        } catch (ValidationException $exception) {
            // The messages name fields and limits of the application's own rules, not data.
            $status = ToolCallStatus::Failed;
            $detail = 'validation';

            return Response::error('The input was refused, nothing was changed: ' . implode(' ', $exception->validator->errors()->all()));
        } catch (Throwable $exception) {
            $this->reportSafely($exception);
            $status = ToolCallStatus::Failed;
            $detail = $exception::class;

            return Response::error('The tool failed and changed nothing. Try again; if it keeps failing, tell an administrator.');
        } finally {
            // The call has happened: a failing audit write is reported, and never replaces its result (the assistant would retry a
            // change that was already made).
            try {
                $fingerprint = ArgumentFingerprint::of($request->all());

                $auditLog->record(new ToolCallRecord(
                    userProvider: $user instanceof Authenticatable ? ConnectorPrincipal::provider() : null,
                    userId: $user instanceof Authenticatable ? ConnectorPrincipal::id($user) : null,
                    clientId: $token?->clientId,
                    tokenId: $token?->id,
                    tool: $this->name(),
                    effect: $this->effect(),
                    status: $status,
                    detail: $detail,
                    affected: $this->touched,
                    argumentBytes: $fingerprint->bytes,
                    argumentHash: $fingerprint->hash,
                    ip: request()->ip(),
                    durationMs: (int) round((microtime(true) - $startedMicro) * 1000),
                    calledAt: $startedAt,
                ));
            } catch (Throwable $auditFailure) {
                $this->reportSafely($auditFailure);
            }
        }
    }

    /** @return array<string, mixed> */
    public function annotations(): array
    {
        return [
            ...parent::annotations(),
            'readOnlyHint' => $this->effect() === ConnectorEffect::Read,
            'destructiveHint' => false,
            'openWorldHint' => false,
        ];
    }

    /** The same decision the admin makes for this action: a policy or a gate. A refusal ends the call as "denied". */
    protected function authorizeFor(Authenticatable $user, string $ability, mixed $arguments = []): void
    {
        Gate::forUser($user)->authorize($ability, $arguments);
    }

    /** Names the records this call read or changed, for the audit log (`page` => 3). */
    protected function touched(string $kind, int|string ...$ids): void
    {
        $this->touched[$kind] = array_values([...($this->touched[$kind] ?? []), ...$ids]);
    }

    /** A broken reporter (a logger that cannot write) must not replace the result of a call that has happened. */
    private function reportSafely(Throwable $failure): void
    {
        try {
            report($failure);
        } catch (Throwable) {
            // Nothing is left to report to: the response of the tool is what matters.
        }
    }

    private function isError(Response|ResponseFactory $response): bool
    {
        $responses = $response instanceof ResponseFactory ? $response->responses() : collect([$response]);

        return $responses->contains(static fn (Response $item): bool => $item->isError());
    }
}
