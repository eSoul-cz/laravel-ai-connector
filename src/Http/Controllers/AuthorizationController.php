<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Http\Controllers;

use ESoul\LaravelAiConnector\AccessLevel;
use ESoul\LaravelAiConnector\AiConnector;
use ESoul\LaravelAiConnector\Oauth\PendingAuthorizations;
use ESoul\LaravelAiConnector\Oauth\Server;
use ESoul\LaravelAiConnector\Registration\ClientStore;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;
use LogicException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * The authorize endpoint: validates the request (league: client, redirect URI, scopes; here: S256 only, the `resource`),
 * sends a guest to the configured login, and hands a signed-in person to the project's consent view. The consent screen is
 * not part of the package and is never skipped: nothing is approved without a person pressing the button there.
 */
final readonly class AuthorizationController
{
    use RendersOAuthResponses;

    /**
     * The session holds only the token of the last consent screen (`token`), for the tests of a project. The request itself is in
     * PendingAuthorizations, which a concurrent request of the same session cannot overwrite.
     */
    public const string SESSION_KEY = 'ai-connector.authorization';

    public function __construct(private Server $server, private ClientStore $clients, private PendingAuthorizations $pending) {
    }

    public function __invoke(ServerRequestInterface $psrRequest, ResponseInterface $psrResponse, Request $request): Response|View {
        try {
            $authRequest = $this->server->server->validateAuthorizationRequest($psrRequest);
        } catch (OAuthServerException $exception) {
            return $this->oauthError($exception, $psrResponse);
        }

        $redirectUri = $request->query('redirect_uri');

        if ( ! is_string($redirectUri) || $redirectUri === '') {
            return $this->failure('invalid_request', 'The redirect_uri parameter is required.');
        }

        $state = $authRequest->getState();
        $resource = $request->query('resource');

        if ($resource !== null && $resource !== AiConnector::mcpUrl()) {
            return $this->redirectError($redirectUri, $state, 'invalid_target', 'The resource must be ' . AiConnector::mcpUrl() . '.');
        }

        if ($resource === null && config()->boolean('ai-connector.require_resource')) {
            return $this->redirectError($redirectUri, $state, 'invalid_target', 'The resource parameter is required.');
        }

        if ($authRequest->getCodeChallenge() === null || $authRequest->getCodeChallengeMethod() !== 'S256') {
            return $this->redirectError($redirectUri, $state, 'invalid_request', 'PKCE with the S256 method is required.');
        }

        $user = $this->guard()->user();

        if ( ! $user instanceof Authenticatable) {
            return $this->toLogin($request);
        }

        if ( ! AiConnector::mayConnect($user)) {
            abort(403, 'You are not allowed to connect an assistant to this application.');
        }

        $client = $this->clients->find($authRequest->getClient()->getIdentifier());

        if ($client === null) {
            return $this->failure('invalid_client', 'The client is not known.');
        }

        $requested = self::requestedLevel($authRequest);
        $authToken = $this->pending->put(AiConnector::identifier($user), $authRequest);

        $request->session()->put(self::SESSION_KEY, ['token' => $authToken]);

        $view = config()->string('ai-connector.consent.view');

        if ( ! view()->exists($view)) {
            throw new LogicException("The consent view [{$view}] does not exist. The application provides the consent screen; set ai-connector.consent.view (see the package README).");
        }

        return view($view, [
            'client' => $client,
            'clientName' => $client->name,
            'clientUrl' => $client->metadataUrl,
            'redirectHost' => $client->redirectHost($redirectUri),
            'redirectUri' => $redirectUri,
            'registration' => $client->registration,
            'user' => $user,
            'requestedLevel' => $requested,
            'levels' => array_values(array_filter(AccessLevel::cases(), static fn (AccessLevel $level): bool => $requested->atLeast($level))),
            'resource' => AiConnector::mcpUrl(),
            'authToken' => $authToken,
            'approveUrl' => route('ai-connector.approve'),
            'denyUrl' => route('ai-connector.deny'),
            'request' => $request,
        ]);
    }

    /** The highest level the client asked for in its scopes (`read` when it asked for none of ours). */
    public static function requestedLevel(AuthorizationRequestInterface $authRequest): AccessLevel {
        $identifiers = array_map(static fn (ScopeEntityInterface $scope): string => $scope->getIdentifier(), $authRequest->getScopes());

        return AccessLevel::fromScopes($identifiers) ?? AccessLevel::Read;
    }

    private function toLogin(Request $request): Response {
        $route = config('ai-connector.login_route');
        $url = config('ai-connector.login_url');

        if (is_string($route) && $route !== '' && Route::has($route)) {
            $target = route($route);
        } elseif (is_string($url) && $url !== '') {
            $target = $url;
        } else {
            return $this->failure('login_required', 'Sign in to the application first; no login is configured for the AI connector (set ai-connector.login_route, the environment variable AI_CONNECTOR_LOGIN_ROUTE).', 401);
        }

        return redirect()->guest($target);
    }

    private function guard(): Guard|StatefulGuard {
        $name = config('ai-connector.web_guard');

        return Auth::guard(is_string($name) && $name !== '' ? $name : null);
    }

    private function failure(string $error, string $description, int $status = 400): JsonResponse {
        return new JsonResponse(['error' => $error, 'error_description' => $description], $status, ['Cache-Control' => 'no-store']);
    }
}
