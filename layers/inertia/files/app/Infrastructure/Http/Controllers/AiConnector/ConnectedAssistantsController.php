<?php

declare(strict_types=1);

namespace App\Infrastructure\Http\Controllers\AiConnector;

use App\Application\Contract\AiConnector\ConnectorSwitch;
use App\Application\Dto\AiConnector\AssistantConnection;
use App\Domain\AiConnector\ConnectionNotFound;
use App\Domain\AiConnector\ConnectorLevel;
use App\Domain\CQRS\Command\AiConnector\BlockConnectorUserCommand;
use App\Domain\CQRS\Command\AiConnector\RevokeAssistantConnectionCommand;
use App\Domain\CQRS\Command\AiConnector\RevokeConnectorClientCommand;
use App\Domain\CQRS\Command\AiConnector\SwitchConnectorCommand;
use App\Domain\CQRS\Query\AiConnector\ListAssistantConnectionsQuery;
use App\Infrastructure\Http\Controllers\Controller;
use App\Infrastructure\Models\ConnectorUserBlock;
use App\Infrastructure\Models\User;
use Esoul\LaravelCqrs\Facades\CommandBus;
use Esoul\LaravelCqrs\Facades\QueryBus;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Connected assistants": the Claude or ChatGPT connections of the signed-in person, which they can end at once. An admin also sees
 * everybody's, ends an assistant for every user, blocks a user, and switches the whole connector off and on. Every rule (own versus
 * all, who may revoke, block or switch) is enforced by the query and the commands, not by this controller; the middleware of the
 * routes only keeps out the people who may not use the connector at all (EnsureConnectedAssistantsAccess).
 */
final class ConnectedAssistantsController extends Controller
{
    public function __construct(private readonly ConnectorSwitch $switch) {}

    public function index(Request $request): Response
    {
        $user = $this->user($request);
        $everybody = $user->is_admin && $request->boolean('everybody');

        /** @var list<AssistantConnection> $connections */
        $connections = QueryBus::execute(new ListAssistantConnectionsQuery($user, $everybody));

        return Inertia::render('ai-connector/ConnectedAssistants', [
            'connectorOn' => $this->switch->isOn(),
            'connectorUrl' => url(config()->string('ai-connector.path')),
            'isAdmin' => $user->is_admin,
            'everybody' => $everybody,
            'connections' => array_map(static fn (AssistantConnection $connection): array => [
                'key' => $connection->key(),
                'clientId' => $connection->clientId,
                'clientName' => $connection->clientName,
                'clientUrl' => $connection->clientUrl,
                'userId' => $connection->userId,
                'userName' => $connection->userName,
                'level' => $connection->level === ConnectorLevel::Propose ? 'propose' : 'read',
                'blocked' => $connection->userBlocked,
                'connectedAt' => $connection->connectedAt->format('Y-m-d H:i'),
                'lastUsedAt' => $connection->lastUsedAt?->format('Y-m-d H:i'),
            ], $connections),
            'blockedUsers' => $user->is_admin ? $this->blockedUsers() : [],
            'blockableUsers' => $user->is_admin ? $this->blockableUsers() : [],
            'status' => $request->session()->get('status'),
            'warning' => $request->session()->get('warning'),
            // The texts of the addon's page next to the shared ones of the sign-in (the shared prop is one array, so this page repeats it).
            'translations' => [
                ...(array) Inertia::getShared('translations', []),
                'ai-connector' => ['page' => trans('ai-connector.page'), 'levels' => trans('ai-connector.levels')],
            ],
        ]);
    }

    public function revoke(Request $request, int $userId, string $clientId): RedirectResponse
    {
        try {
            CommandBus::dispatch(new RevokeAssistantConnectionCommand($this->user($request), $userId, $clientId));
        } catch (ConnectionNotFound) {
            return back()->with('warning', __('ai-connector.page.not_found'));
        }

        return back()->with('status', __('ai-connector.page.revoked'));
    }

    public function revokeClient(Request $request, string $clientId): RedirectResponse
    {
        try {
            CommandBus::dispatch(new RevokeConnectorClientCommand($this->user($request), $clientId));
        } catch (ConnectionNotFound) {
            return back()->with('warning', __('ai-connector.page.not_found'));
        }

        return back()->with('status', __('ai-connector.page.client_revoked'));
    }

    public function block(Request $request, int $userId): RedirectResponse
    {
        CommandBus::dispatch(new BlockConnectorUserCommand($this->user($request), $userId, true));

        return back()->with('status', __('ai-connector.page.user_blocked'));
    }

    public function unblock(Request $request, int $userId): RedirectResponse
    {
        CommandBus::dispatch(new BlockConnectorUserCommand($this->user($request), $userId, false));

        return back()->with('status', __('ai-connector.page.user_unblocked'));
    }

    public function switchOn(Request $request): RedirectResponse
    {
        CommandBus::dispatch(new SwitchConnectorCommand($this->user($request), true));

        return back()->with('status', __('ai-connector.page.switched_on'));
    }

    public function switchOff(Request $request): RedirectResponse
    {
        CommandBus::dispatch(new SwitchConnectorCommand($this->user($request), false));

        return back()->with('status', __('ai-connector.page.switched_off'));
    }

    /**
     * A block outlives the connections it cut off: once the last one is gone no row carries the toggle, so the blocked people are listed apart.
     *
     * @return list<array{id: int, name: string}>
     */
    private function blockedUsers(): array
    {
        $users = [];

        foreach (User::query()->whereIn('id', ConnectorUserBlock::query()->select('user_id'))->orderBy('name')->pluck('name', 'id') as $id => $name) {
            $users[] = ['id' => (int) $id, 'name' => is_string($name) ? $name : (string) $id];
        }

        return $users;
    }

    /**
     * The users an admin may block, whether or not they have connected anything yet: everybody who is not blocked.
     *
     * @return list<array{id: int, name: string}>
     */
    private function blockableUsers(): array
    {
        $users = [];

        foreach (User::query()->whereNotIn('id', ConnectorUserBlock::query()->select('user_id'))->orderBy('name')->pluck('name', 'id') as $id => $name) {
            $users[] = ['id' => (int) $id, 'name' => is_string($name) ? $name : (string) $id];
        }

        return $users;
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        abort_unless($user instanceof User, 403);

        return $user;
    }
}
