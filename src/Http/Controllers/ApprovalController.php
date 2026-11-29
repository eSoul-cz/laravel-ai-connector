<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Http\Controllers;

use ESoul\LaravelAiConnector\AccessLevel;
use ESoul\LaravelAiConnector\AiConnector;
use ESoul\LaravelAiConnector\Oauth\Server;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Passport\Bridge\Client;
use Laravel\Passport\Bridge\Scope;
use Laravel\Passport\Bridge\User;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\RequestTypes\AuthorizationRequest;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * The decision on the consent screen. The pending request lives in the session of the person who saw the screen and is used
 * once, by that person, within a few minutes. The level they choose can be lower than what the client asked for, never
 * higher; the authorization response carries `iss`.
 */
final readonly class ApprovalController
{
    use RendersOAuthResponses;

    public function __construct(private Server $server) {
    }

    public function approve(Request $request, ResponseInterface $psrResponse): Response {
        $pending = $this->pending($request);

        if ($pending instanceof JsonResponse) {
            return $pending;
        }

        [$authRequest, $user] = $pending;

        $requested = AuthorizationController::requestedLevel($authRequest);
        $chosen = AccessLevel::tryFrom($this->string($request->input('level'))) ?? AccessLevel::Read;
        $granted = $chosen->lower($requested);

        $authRequest->setScopes(array_map(static fn (string $scope): Scope => new Scope($scope), $granted->scopes()));
        $authRequest->setUser(new User(AiConnector::identifier($user)));
        $authRequest->setAuthorizationApproved(true);

        return $this->complete($authRequest, $psrResponse);
    }

    public function deny(Request $request, ResponseInterface $psrResponse): Response {
        $pending = $this->pending($request);

        if ($pending instanceof JsonResponse) {
            return $pending;
        }

        [$authRequest, $user] = $pending;

        $authRequest->setUser(new User(AiConnector::identifier($user)));
        $authRequest->setAuthorizationApproved(false);

        return $this->complete($authRequest, $psrResponse);
    }

    private function complete(AuthorizationRequestInterface $authRequest, ResponseInterface $psrResponse): Response {
        try {
            $response = $this->server->server->completeAuthorizationRequest($authRequest, $psrResponse);
        } catch (OAuthServerException $exception) {
            return $this->oauthError($exception, $psrResponse);
        }

        return $this->toResponse($this->withIssuer($response));
    }

    /** @return array{0: AuthorizationRequestInterface, 1: Authenticatable}|JsonResponse */
    private function pending(Request $request): array|JsonResponse {
        $name = config('ai-connector.web_guard');
        $user = Auth::guard(is_string($name) && $name !== '' ? $name : null)->user();

        if ( ! $user instanceof Authenticatable) {
            return $this->failure('login_required', 'Sign in first.', 401);
        }

        if ( ! AiConnector::mayConnect($user)) {
            abort(403, 'You are not allowed to connect an assistant to this application.');
        }

        // The state is used once, whatever the outcome.
        $state = $request->session()->pull(AuthorizationController::SESSION_KEY);
        $token = $request->input('auth_token');

        if (
            ! is_array($state)
            || ! is_string($token) || ! is_string($state['token'] ?? null) || ! hash_equals($state['token'], $token)
            || ($state['user'] ?? null) !== AiConnector::identifier($user)
            || ! is_int($state['expires'] ?? null) || $state['expires'] < now()->getTimestamp()
            || ! is_string($state['request'] ?? null)
        ) {
            return $this->failure('invalid_request', 'The authorization request is not pending any more. Start again from the assistant.');
        }

        $authRequest = unserialize($state['request'], ['allowed_classes' => [AuthorizationRequest::class, Client::class, Scope::class, User::class]]);

        if ( ! $authRequest instanceof AuthorizationRequestInterface) {
            return $this->failure('invalid_request', 'The authorization request is not pending any more. Start again from the assistant.');
        }

        return [$authRequest, $user];
    }

    private function failure(string $error, string $description, int $status = 400): JsonResponse {
        return new JsonResponse(['error' => $error, 'error_description' => $description], $status, ['Cache-Control' => 'no-store']);
    }

    private function string(mixed $value): string {
        return is_string($value) ? $value : '';
    }
}
