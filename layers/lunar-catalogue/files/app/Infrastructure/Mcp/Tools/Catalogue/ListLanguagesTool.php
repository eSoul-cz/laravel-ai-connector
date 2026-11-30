<?php

declare(strict_types=1);

namespace App\Infrastructure\Mcp\Tools\Catalogue;

use App\Application\Dto\Catalogue\LanguageSummary;
use App\Domain\AiConnector\ConnectorEffect;
use App\Domain\CQRS\Query\Catalogue\ListLanguagesQuery;
use Esoul\LaravelCqrs\Facades\QueryBus;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('list_languages')]
#[Title('List languages')]
#[Description('Lists the languages of the shop: code, name and which one is the default. The code is the `language` of a text proposal; without one the default language is used.')]
final class ListLanguagesTool extends CatalogueTool
{
    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    protected function effect(): ConnectorEffect
    {
        return ConnectorEffect::Read;
    }

    protected function execute(Request $request, Authenticatable $user): Response|ResponseFactory
    {
        if (($refused = $this->refuseUnknownArguments($request, [])) instanceof Response) {
            return $refused;
        }

        return Response::structured([
            'languages' => array_map(static fn (LanguageSummary $language): array => ['code' => $language->code, 'name' => $language->name, 'default' => $language->isDefault], QueryBus::execute(new ListLanguagesQuery($user))),
        ]);
    }
}
