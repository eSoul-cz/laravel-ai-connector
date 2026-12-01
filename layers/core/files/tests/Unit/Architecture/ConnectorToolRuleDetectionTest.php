<?php

declare(strict_types=1);

namespace Tests\Unit\Architecture;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Architecture\ConnectorToolRules;
use Tests\Support\Architecture\SourceFile;
use Tests\Support\Architecture\ToolSource;
use Tests\Support\Architecture\Violation;

/**
 * Proves that each rule of ConnectorToolRules reports a breach, so that ConnectorToolRulesTest passing over a few compliant tools
 * means something. The samples are in-memory source code; nothing here is autoloaded or analysed as application code. A new rule or kind
 * of breach gets a sample here.
 */
final class ConnectorToolRuleDetectionTest extends TestCase
{
    /** The principal model of a variant with the customer `User`, so these tests do not depend on the file of the variant they run in. */
    private const array USER = ['App\Infrastructure\Models\User'];

    private const string COMPLIANT = <<<'PHP'
        <?php
        namespace App\Infrastructure\Mcp\Tools\Cms;
        use App\Domain\AiConnector\ConnectorEffect;
        use App\Domain\CQRS\Command\Cms\ProposePageRevisionCommand;
        use App\Infrastructure\Mcp\Tools\ConnectorTool;
        use App\Infrastructure\Models\User;
        use Esoul\LaravelCqrs\Facades\CommandBus;
        use Laravel\Mcp\Server\Attributes\Description;
        #[Description('Proposes a change.')]
        final class ProposeRevisionTool extends ConnectorTool
        {
            protected function effect(): ConnectorEffect { return ConnectorEffect::Propose; }
            protected function execute($request, User $user) { return CommandBus::dispatch(new ProposePageRevisionCommand($user, $request->get('page'))); }
        }
        PHP;

    /** @return iterable<string, array{string, list<string>}> */
    public static function provideDependencySamples(): iterable
    {
        yield 'the Mail facade' => ['use Illuminate\Support\Facades\Mail;', ['Illuminate\Support\Facades\Mail']];
        yield 'the Http facade' => ['use Illuminate\Support\Facades\Http;', ['Illuminate\Support\Facades\Http']];
        yield 'the DB facade' => ['use Illuminate\Support\Facades\DB;', ['Illuminate\Support\Facades\DB']];
        yield 'a global facade alias' => ['use DB;', ['Illuminate\Support\Facades\DB (alias DB)']];
        yield 'the Artisan facade' => ['use Illuminate\Support\Facades\Artisan;', ['Illuminate\Support\Facades\Artisan']];
        yield 'a notification' => ['use Illuminate\Notifications\Notification;', ['Illuminate\Notifications\Notification']];
        yield 'a mailable' => ['use Illuminate\Mail\Mailable;', ['Illuminate\Mail\Mailable']];
        yield 'an Eloquent class' => ['use Illuminate\Database\Eloquent\Model;', ['Illuminate\Database\Eloquent\Model']];
        yield 'the HTTP client' => ['use Illuminate\Http\Client\Factory;', ['Illuminate\Http\Client\Factory']];
        yield 'Guzzle' => ['use GuzzleHttp\Client;', ['GuzzleHttp\Client']];
        yield 'a process' => ['use Symfony\Component\Process\Process;', ['Symfony\Component\Process\Process']];
        yield 'a model of the project' => ['use App\Infrastructure\Models\Page;', ['App\Infrastructure\Models\Page']];
        yield 'a command outside the allowlist' => ['use App\Domain\CQRS\Command\Cms\PublishWebsiteCommand;', ['App\Domain\CQRS\Command\Cms\PublishWebsiteCommand']];
        yield 'a model written fully qualified in the code' => ['final class X { public function f(): void { \Illuminate\Support\Facades\Mail::send(); } }', ['Illuminate\Support\Facades\Mail']];
        yield 'Passport itself' => ['use Laravel\Passport\Token;', ['Laravel\Passport\Token']];
    }

    /** @return iterable<string, array{string, string}> */
    public static function provideCallSamples(): iterable
    {
        yield 'an Eloquent save' => ['$page->save();', 'save()'];
        yield 'a static create' => ['Page::create([]);', 'create()'];
        yield 'a save in mixed case' => ['$page->Save();', 'Save()'];
        yield 'a static create in upper case' => ['Page::CREATE([]);', 'CREATE()'];
        yield 'a raw where in mixed case' => ['$query->WhereRaw("1 = 1");', 'WhereRaw()'];
        yield 'an update' => ['$page->update(["a" => 1]);', 'update()'];
        yield 'a delete' => ['$page->delete();', 'delete()'];
        yield 'a force fill' => ['$page->forceFill([]);', 'forceFill()'];
        yield 'a mail send' => ['$mailer->send($mail);', 'send()'];
        yield 'a queued job through the helper' => ['dispatch(new Job());', 'dispatch()'];
        yield 'a job dispatched on an object' => ['$bus->dispatch(new Job());', 'dispatch()'];
        yield 'an event' => ['event(new Happened());', 'event()'];
        yield 'file_put_contents' => ['file_put_contents("x", "y");', 'file_put_contents()'];
        yield 'file_get_contents (an outbound call)' => ['file_get_contents("https://example.com");', 'file_get_contents()'];
        yield 'curl' => ['curl_exec($handle);', 'curl_exec()'];
        yield 'a shell command' => ['shell_exec("ls");', 'shell_exec()'];
        yield 'a raw statement' => ['$db->statement("drop table pages");', 'statement()'];
        yield 'a raw where' => ['$query->whereRaw("1 = 1");', 'whereRaw()'];
        yield 'an upsert' => ['$query->upsert([], []);', 'upsert()'];
        yield 'a storage put' => ['$disk->put("a", "b");', 'put()'];
        yield 'a static call to a bus other than the two' => ['Bus::dispatch(new Job());', 'dispatch()'];
        yield 'a fully qualified file_put_contents' => ['\file_put_contents("x", "y");', 'file_put_contents()'];
        yield 'a fully qualified file_put_contents in mixed case' => ['\FiLe_PuT_CoNtEnTs("x", "y");', 'file_put_contents()'];
        yield 'a dispatch helper in mixed case' => ['DiSpAtCh(new Job());', 'dispatch()'];
        yield 'a fully qualified dispatch helper' => ['\dispatch(new Job());', 'dispatch()'];
        yield 'eval' => ['eval($code);', 'eval()'];
    }

    /** @return iterable<string, array{string, string}> */
    public static function provideStructureSamples(): iterable
    {
        $head = "<?php\nnamespace App\\Infrastructure\\Mcp\\Tools;\nuse Laravel\\Mcp\\Server\\Attributes\\Description;\n";

        yield 'a tool that does not extend the base' => [$head . "#[Description('x')]\nfinal class Sample { protected function effect() {} }", 'Every tool extends'];
        yield 'a tool that extends something else' => [$head . "#[Description('x')]\nfinal class Sample extends Tool { protected function effect() {} }", 'Every tool extends'];
        yield 'a tool without an effect' => [$head . "#[Description('x')]\nfinal class Sample extends ConnectorTool {}", 'declares its effect'];
        yield 'a tool without a description attribute' => [$head . 'final class Sample extends ConnectorTool { protected function effect() {} }', 'static description: the Description attribute'];
        yield 'a tool that builds its description' => [$head . "#[Description('x')]\nfinal class Sample extends ConnectorTool { protected function effect() {} public function description(): string { return Page::first()->title; } }", 'never builds it at runtime'];
        yield 'a tool that takes over handle()' => [$head . "#[Description('x')]\nfinal class Sample extends ConnectorTool { protected function effect() {} public function handle() {} }", 'leaves handle()'];
        yield 'a tool that sets its own annotations' => [$head . "#[Description('x')]\nfinal class Sample extends ConnectorTool { protected function effect() {} public function annotations(): array { return []; } }", 'leaves handle()'];
        yield 'a file without a class' => ["<?php\nnamespace App\\Infrastructure\\Mcp\\Tools;\nfunction helper() {}\n", 'declares a tool class'];
    }

    /** @param  list<string>  $expected */
    #[DataProvider('provideDependencySamples')]
    public function test_a_forbidden_dependency_is_reported(string $code, array $expected): void
    {
        $tool = self::tool("<?php\nnamespace App\\Infrastructure\\Mcp\\Tools;\n" . $code . "\n");

        $violations = ConnectorToolRules::dependencies([$tool], ['App\Domain\CQRS\Command\Cms\ProposePageRevisionCommand'], self::USER);

        self::assertSame($expected, array_map(static fn (Violation $violation): string => $violation->subject, $violations));
    }

    public function test_a_compliant_tool_is_not_reported(): void
    {
        $tool = self::tool(self::COMPLIANT);

        self::assertSame([], ConnectorToolRules::dependencies([$tool], ['App\Domain\CQRS\Command\Cms\ProposePageRevisionCommand'], self::USER));
        self::assertSame([], ConnectorToolRules::calls([$tool]));
        self::assertSame([], ConnectorToolRules::structure([$tool, self::tool("<?php\nnamespace App\\Infrastructure\\Mcp\\Tools;\nabstract class ConnectorTool {}\n", 'app/Infrastructure/Mcp/Tools/ConnectorTool.php')]));
    }

    public function test_the_user_model_and_the_command_of_the_allowlist_are_allowed(): void
    {
        $tool = self::tool("<?php\nuse App\\Infrastructure\\Models\\User;\nuse App\\Domain\\CQRS\\Command\\Cms\\ProposePageRevisionCommand;\n");

        self::assertSame([], ConnectorToolRules::dependencies([$tool], ['App\Domain\CQRS\Command\Cms\ProposePageRevisionCommand'], self::USER));
        self::assertCount(1, ConnectorToolRules::dependencies([$tool], [], self::USER));
    }

    public function test_a_model_is_allowed_only_when_the_list_names_it(): void
    {
        $tool = self::tool("<?php\nuse App\\Infrastructure\\Models\\Staff;\n");

        // Strict: with no model allowed (the list of a layer is not this test's business) the tool is reported.
        self::assertCount(1, ConnectorToolRules::dependencies([$tool], [], []));
        self::assertCount(1, ConnectorToolRules::dependencies([$tool], [], ['App\Infrastructure\Models\User']));
        // A layer whose principal is another model names it, and the models are matched by their namespace boundary.
        self::assertSame([], ConnectorToolRules::dependencies([$tool], [], ['App\Infrastructure\Models\User', 'App\Infrastructure\Models\Staff']));
        self::assertCount(1, ConnectorToolRules::dependencies([self::tool("<?php\nuse App\\Infrastructure\\Models\\StaffNote;\n")], [], ['App\Infrastructure\Models\Staff']));
    }

    #[DataProvider('provideCallSamples')]
    public function test_a_forbidden_call_is_reported(string $statement, string $expected): void
    {
        $tool = self::tool("<?php\nfinal class Sample { public function f(): void { {$statement} } }\n");

        $violations = ConnectorToolRules::calls([$tool]);

        self::assertSame([$expected], array_map(static fn (Violation $violation): string => $violation->subject, $violations));
    }

    public function test_the_two_buses_are_the_way_in(): void
    {
        $tool = self::tool("<?php\nfinal class Sample { public function f(): void { CommandBus::dispatch(new C()); QueryBus::execute(new Q()); \$request->get('x'); } }\n");

        self::assertSame([], ConnectorToolRules::calls([$tool]));
    }

    #[DataProvider('provideStructureSamples')]
    public function test_a_tool_that_is_not_built_for_the_base_is_reported(string $code, string $expected): void
    {
        $violations = ConnectorToolRules::structure([self::tool($code)]);

        self::assertNotSame([], $violations);
        self::assertStringContainsString($expected, $violations[0]->rule);
    }

    public function test_a_tool_may_extend_another_class_of_the_directory_that_extends_the_base(): void
    {
        $base = "<?php\nnamespace App\\Infrastructure\\Mcp\\Tools\\Cms;\nuse Laravel\\Mcp\\Server\\Attributes\\Description;\n";
        $tools = [
            self::tool($base . 'abstract class CmsTool extends ConnectorTool {}', 'app/Infrastructure/Mcp/Tools/Cms/CmsTool.php'),
            self::tool($base . "#[Description('x')]\nfinal class ListPagesTool extends CmsTool { protected function effect() {} }", 'app/Infrastructure/Mcp/Tools/Cms/ListPagesTool.php'),
        ];

        self::assertSame([], ConnectorToolRules::structure($tools));
    }

    public function test_the_scan_finds_the_tools_of_the_project(): void
    {
        // scan() throws when the directory is missing, so the rules never pass over nothing.
        self::assertNotSame([], ConnectorToolRules::scan());
    }

    /**
     * @return array{0: SourceFile, 1: ToolSource}
     */
    private static function tool(string $code, string $path = 'app/Infrastructure/Mcp/Tools/Sample.php'): array
    {
        return [SourceFile::fromCode($path, $code), ToolSource::fromCode($path, $code)];
    }
}
