<?php

declare(strict_types=1);

namespace App\Infrastructure\Mcp\Tools\Cms;

use App\Domain\Cms\InvalidPageContent;
use App\Domain\Cms\Message;
use App\Domain\CQRS\Query\Cms\ListBlockTypesQuery;
use App\Infrastructure\Localization\MessageText;
use App\Infrastructure\Mcp\Tools\ConnectorTool;
use App\Infrastructure\Models\User;
use DateTimeInterface;
use ESoul\LaravelAiConnector\AiConnector;
use ESoul\LaravelAiConnector\Registration\ClientStore;
use Esoul\LaravelCqrs\Facades\QueryBus;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\App;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use LogicException;

/**
 * The base of the content tools of `laravel-cms` (ADR-0004, Decision 9). A content tool reads pages through the Application's queries
 * or proposes a change through its commands, with the user the assistant acts as: a draft of a new page, a pending revision of an
 * existing one. No tool publishes, deletes, or sets `is_published`, `is_home`, `sort` or `noindex`, and none reads form submissions.
 */
abstract class CmsTool extends ConnectorTool
{
    /**
     * The `blocks` of a tool's input schema come from the block catalogue, the one definition of the block types, their fields and
     * maximum lengths, so the schema the assistant sees cannot drift from what the commands accept.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $tool = parent::toArray();
        $properties = $tool['inputSchema']['properties'] ?? null;

        if (is_array($properties) && is_array($properties['blocks'] ?? null)) {
            $description = $properties['blocks']['description'] ?? null;
            $schema = QueryBus::execute(new ListBlockTypesQuery())->blocksJsonSchema();

            $properties['blocks'] = is_string($description) ? [...$schema, 'description' => $description] : $schema;
            $tool['inputSchema']['properties'] = $properties;
        }

        return $tool;
    }

    /** The name of the assistant the user connected ("Claude", "ChatGPT"), which a revision shows as "<user> via <assistant>". */
    protected function assistantName(Authenticatable $user): ?string
    {
        $token = AiConnector::accessToken($user);
        $name = $token === null ? null : app(ClientStore::class)->find($token->clientId)?->name;

        return $name === null || $name === '' ? null : $name;
    }

    /** The commands of the content layer take the `User` of the application: the principal of this variant is one, any other is a setup error. */
    protected function author(Authenticatable $user): User
    {
        return $user instanceof User ? $user : throw new LogicException('The content tools of the AI connector act as an ' . User::class . ', not as ' . $user::class . '.');
    }

    /**
     * An argument the tool does not have is refused instead of ignored, so an assistant never believes it set `is_published` or `is_home`.
     *
     * @param  list<string>  $allowed
     */
    protected function refuseUnknownArguments(Request $request, array $allowed): ?Response
    {
        $unknown = array_diff(array_map(strval(...), array_keys($request->all())), $allowed);

        if ($unknown === []) {
            return null;
        }

        $accepts = $allowed === [] ? 'takes no arguments' : 'accepts only ' . implode(', ', $allowed);

        return Response::error("Nothing was changed. This tool {$accepts}; not accepted: " . implode(', ', $unknown) . '. An assistant cannot publish, hide or delete a page, set the home page or the noindex flag, or change the order of pages: a person does that in the admin.');
    }

    /** The content was refused by the block catalogue or the page's rules: every problem, so the assistant can fix them all at once. */
    protected function refusedContent(InvalidPageContent $invalid): Response
    {
        return Response::error("Nothing was saved. The content is not valid:\n- " . implode("\n- ", array_map($this->problemText(...), $invalid->problems)));
    }

    /**
     * The copy of a problem or a refusal the domain names by key. The assistant reads every word of a tool's answer and the tools
     * speak English, so it is rendered in English, not in the language of the application (which may be the client's own).
     */
    protected function problemText(Message $problem): string
    {
        $locale = App::getLocale();
        App::setLocale('en');

        try {
            return MessageText::render($problem);
        } finally {
            App::setLocale($locale);
        }
    }

    /**
     * The blocks of a call, which the validation has made a list of arrays.
     *
     * @return list<array<string, mixed>>
     */
    protected function blocks(mixed $blocks): array
    {
        $list = [];

        foreach (is_array($blocks) ? $blocks : [] as $block) {
            if (is_array($block)) {
                /** @var array<string, mixed> $block */
                $list[] = $block;
            }
        }

        return $list;
    }

    protected function isoDate(?DateTimeInterface $date): ?string
    {
        return $date?->format(DATE_ATOM);
    }
}
