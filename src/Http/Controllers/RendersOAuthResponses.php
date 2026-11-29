<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Http\Controllers;

use ESoul\LaravelAiConnector\AiConnector;
use Illuminate\Http\RedirectResponse;
use League\OAuth2\Server\Exception\OAuthServerException;
use Psr\Http\Message\ResponseInterface;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Component\HttpFoundation\Response;

/** Turns the PSR-7 responses and errors of league's server into Laravel responses, and adds `iss` to authorization responses. */
trait RendersOAuthResponses
{
    private function toResponse(ResponseInterface $response): Response {
        return new HttpFoundationFactory()->createResponse($response);
    }

    /** An OAuth error as league renders it: JSON for the token endpoint, a redirect when the request carries a valid redirect URI. */
    private function oauthError(OAuthServerException $exception, ResponseInterface $response): Response {
        return $this->toResponse($this->withIssuer($exception->generateHttpResponse($response)));
    }

    /** RFC 9207: every authorization response, success or error, tells the client which server it came from. */
    private function withIssuer(ResponseInterface $response): ResponseInterface {
        $location = $response->getHeaderLine('Location');

        if ($location === '' || $response->getStatusCode() < 300 || $response->getStatusCode() >= 400) {
            return $response;
        }

        return $response->withHeader('Location', $this->appendQuery($location, ['iss' => AiConnector::issuer()]));
    }

    /** @param  array<string, string>  $parameters */
    private function appendQuery(string $uri, array $parameters): string {
        $fragment = '';
        $hash = strpos($uri, '#');

        if ($hash !== false) {
            $fragment = substr($uri, $hash);
            $uri = substr($uri, 0, $hash);
        }

        return $uri . (str_contains($uri, '?') ? '&' : '?') . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986) . $fragment;
    }

    /** An OAuth error redirect (RFC 6749 section 4.1.2.1) for a request whose client and redirect URI are already validated. */
    private function redirectError(string $redirectUri, ?string $state, string $error, string $description): Response {
        $parameters = ['error' => $error, 'error_description' => $description];

        if ($state !== null && $state !== '') {
            $parameters['state'] = $state;
        }

        $parameters['iss'] = AiConnector::issuer();

        return new RedirectResponse($this->appendQuery($redirectUri, $parameters));
    }
}
