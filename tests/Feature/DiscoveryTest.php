<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Tests\Feature;

use ESoul\LaravelAiConnector\AiConnector;
use ESoul\LaravelAiConnector\Tests\TestCase;

final class DiscoveryTest extends TestCase
{
    public function test_the_protected_resource_document_is_served_with_the_path_inserted(): void {
        $this->getJson('/.well-known/oauth-protected-resource/mcp')
            ->assertOk()
            ->assertExactJson([
                'resource' => 'https://app.test/mcp',
                'authorization_servers' => ['https://app.test'],
                'scopes_supported' => ['read', 'propose'],
                'bearer_methods_supported' => ['header'],
                'resource_name' => config('app.name'),
            ]);
    }

    public function test_the_bare_well_known_url_serves_the_same_document(): void {
        $this->getJson('/.well-known/oauth-protected-resource')
            ->assertOk()
            ->assertJsonPath('resource', 'https://app.test/mcp');
    }

    public function test_a_path_that_is_not_the_resource_is_not_a_document_of_this_server(): void {
        $this->getJson('/.well-known/oauth-protected-resource/other')->assertNotFound();
        $this->getJson('/.well-known/oauth-protected-resource/mcp/deeper')->assertNotFound();
    }

    public function test_the_resource_equals_the_connector_url_exactly_in_path_mode(): void {
        config(['ai-connector.path' => 'admin/mcp']);

        $this->getJson('/.well-known/oauth-protected-resource/admin/mcp')
            ->assertOk()
            ->assertJsonPath('resource', 'https://app.test/admin/mcp');
        $this->getJson('/.well-known/oauth-protected-resource/mcp')->assertNotFound();

        self::assertSame('https://app.test/.well-known/oauth-protected-resource/admin/mcp', AiConnector::resourceMetadataUrl());
    }

    public function test_the_authorization_server_advertises_what_the_assistants_look_for(): void {
        $this->getJson('/.well-known/oauth-authorization-server')
            ->assertOk()
            ->assertExactJson([
                'issuer' => 'https://app.test',
                'authorization_endpoint' => 'https://app.test/oauth/authorize',
                'token_endpoint' => 'https://app.test/oauth/token',
                'response_types_supported' => ['code'],
                'grant_types_supported' => ['authorization_code', 'refresh_token'],
                'code_challenge_methods_supported' => ['S256'],
                'token_endpoint_auth_methods_supported' => ['none'],
                'scopes_supported' => ['read', 'propose', 'offline_access'],
                'client_id_metadata_document_supported' => true,
                'authorization_response_iss_parameter_supported' => true,
                'registration_endpoint' => 'https://app.test/oauth/register',
            ]);
    }

    public function test_the_authorization_server_document_answers_a_path_inserted_url_too(): void {
        $this->getJson('/.well-known/oauth-authorization-server/mcp')
            ->assertOk()
            ->assertJsonPath('issuer', 'https://app.test');
    }

    public function test_the_issuer_can_be_configured(): void {
        config(['ai-connector.issuer' => 'https://auth.example.com/']);

        $this->getJson('/.well-known/oauth-authorization-server')->assertJsonPath('issuer', 'https://auth.example.com');
        $this->getJson('/.well-known/oauth-protected-resource/mcp')->assertJsonPath('authorization_servers', ['https://auth.example.com']);
    }

    public function test_every_route_of_the_package_is_404_while_the_connector_is_off(): void {
        config(['ai-connector.enabled' => false]);

        $this->getJson('/.well-known/oauth-protected-resource/mcp')->assertNotFound();
        $this->getJson('/.well-known/oauth-authorization-server')->assertNotFound();
        $this->postJson('/oauth/register', ['redirect_uris' => [self::REDIRECT_URI]])->assertNotFound();
        $this->postJson('/oauth/token', [])->assertNotFound();
        $this->get('/oauth/authorize')->assertNotFound();
        $this->mcp(null, 'tools/list')->assertNotFound();
    }

    public function test_the_application_can_put_its_own_switch_in_front(): void {
        AiConnector::enabledUsing(static fn (): bool => false);

        $this->getJson('/.well-known/oauth-protected-resource/mcp')->assertNotFound();
        $this->mcp(null, 'tools/list')->assertNotFound();

        AiConnector::enabledUsing(static fn (): bool => true);
        config(['ai-connector.enabled' => false]);

        $this->getJson('/.well-known/oauth-protected-resource/mcp')->assertOk();
    }

    public function test_the_metadata_url_of_an_application_under_a_prefix_has_the_well_known_segment_after_the_authority(): void {
        $this->rootUrl('https://app.test/backend');

        self::assertSame('https://app.test/backend/mcp', AiConnector::mcpUrl());
        // RFC 9728 section 3.1: the prefix is part of the resource's path, not of the authority, so it appears once.
        self::assertSame('https://app.test/.well-known/oauth-protected-resource/backend/mcp', AiConnector::resourceMetadataUrl());

        // The proxy hands that URL to the application as it is, and the route serves it.
        $this->getJson('https://app.test/.well-known/oauth-protected-resource/backend/mcp')->assertOk()->assertJsonPath('resource', 'https://app.test/backend/mcp');

        $this->rootUrl('https://app.test:8443/backend');

        self::assertSame('https://app.test:8443/.well-known/oauth-protected-resource/backend/mcp', AiConnector::resourceMetadataUrl());
    }
}
