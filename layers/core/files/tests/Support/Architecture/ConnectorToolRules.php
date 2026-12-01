<?php

declare(strict_types=1);

namespace Tests\Support\Architecture;

use FilesystemIterator;
use InvalidArgumentException;
use JsonException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * The rules of ADR-0004, Decision 8, for the classes of the AI connector's tools (`App\Infrastructure\Mcp\Tools`), the way
 * LayerRules holds the layer rules: a tool only reads or proposes. It writes no model, sends no mail or message, calls no URL, runs no
 * query of its own, no command outside the allowlist (`tests/Support/AiConnector/allowed-commands.json`, named in the pull request
 * that adds a tool) and no model but the principal it acts as (`allowed-models.json`). It calls Application commands and queries with the user, through the `CommandBus` and `QueryBus` facades.
 *
 * Every rule returns its violations; an empty list means the rule holds. ConnectorToolRuleDetectionTest proves that each rule reports a
 * breach, so a pass over a project without tools is not vacuous. A violation is fixed in the tool, never by loosening a rule.
 */
final class ConnectorToolRules
{
    public const string TOOLS_DIRECTORY = 'app/Infrastructure/Mcp/Tools';

    public const string BASE_CLASS = 'ConnectorTool';

    private const string COMMANDS = 'App\Domain\CQRS\Command';

    /** What a tool must not touch: writing, sending, calling out, running queries, processes, jobs. */
    private const array FORBIDDEN_DEPENDENCIES = [
        'Illuminate\Support\Facades\Mail',
        'Illuminate\Support\Facades\Http',
        'Illuminate\Support\Facades\DB',
        'Illuminate\Support\Facades\Artisan',
        'Illuminate\Support\Facades\Process',
        'Illuminate\Support\Facades\Notification',
        'Illuminate\Support\Facades\Schema',
        'Illuminate\Support\Facades\Storage',
        'Illuminate\Support\Facades\File',
        'Illuminate\Support\Facades\Queue',
        'Illuminate\Support\Facades\Bus',
        'Illuminate\Support\Facades\Event',
        'Illuminate\Mail',
        'Illuminate\Notifications',
        'Illuminate\Http\Client',
        'Illuminate\Database',
        'Illuminate\Process',
        'Illuminate\Console',
        'Illuminate\Queue',
        'Illuminate\Bus',
        'Illuminate\Filesystem',
        'Symfony\Component\Process',
        'GuzzleHttp',
        'Laravel\Passport',
    ];

    private const string MODELS = 'App\Infrastructure\Models';

    /** Functions that write, send, call out or run something. */
    private const array FORBIDDEN_FUNCTIONS = [
        'mail', 'curl_init', 'curl_exec', 'curl_multi_exec', 'file_get_contents', 'file_put_contents', 'fopen', 'fwrite', 'fputs', 'unlink', 'rename',
        'copy', 'mkdir', 'rmdir', 'touch', 'exec', 'shell_exec', 'system', 'passthru', 'proc_open', 'popen', 'eval', 'dispatch', 'dispatch_sync',
        'event', 'broadcast', 'fsockopen', 'stream_socket_client',
    ];

    /** Methods that write or send, whoever the receiver is (a model, a query builder, a mailer, a filesystem, a queue). */
    private const array FORBIDDEN_METHODS = [
        'save', 'saveQuietly', 'saveOrFail', 'create', 'forceCreate', 'createQuietly', 'update', 'updateQuietly', 'updateOrCreate', 'firstOrCreate',
        'delete', 'deleteQuietly', 'forceDelete', 'destroy', 'insert', 'insertOrIgnore', 'upsert', 'increment', 'decrement', 'truncate',
        'forceFill', 'fill', 'touch', 'push', 'sync', 'attach', 'detach', 'send', 'sendNow', 'queue', 'later', 'notify', 'put', 'putFile', 'store',
        'storeAs', 'dispatch', 'dispatchSync', 'raw', 'statement', 'unprepared', 'selectRaw', 'whereRaw',
    ];

    /** The one place a tool reaches the application's commands and queries. */
    private const array BUSES = ['CommandBus', 'QueryBus'];

    /**
     * @param  list<array{0: SourceFile, 1: ToolSource}>  $tools
     * @param  list<string>  $allowedCommands  fully qualified class names of the commands a tool may use
     * @param  list<string>|null  $allowedModels  the models a tool may name (the principal it acts as); null reads allowed-models.json
     * @return list<Violation>
     */
    public static function dependencies(array $tools, array $allowedCommands, ?array $allowedModels = null): array
    {
        $allowedModels ??= self::allowedModels();
        $violations = [];
        $rule = 'A tool only reads or proposes: no write, mail, notification, outbound call, raw query, process, job or model of its own; commands come from the allowlist';

        foreach ($tools as [$file]) {
            foreach ($file->dependencies as $dependency) {
                $name = $dependency['name'];
                $forbidden = self::within($name, self::FORBIDDEN_DEPENDENCIES)
                    || (self::within($name, [self::MODELS]) && ! self::within($name, $allowedModels))
                    || (self::within($name, [self::COMMANDS]) && ! in_array(self::bare($name), $allowedCommands, true));

                if ($forbidden) {
                    $violations[] = new Violation($file->path, $dependency['line'], $name, $rule);
                }
            }
        }

        return $violations;
    }

    /**
     * @param  list<array{0: SourceFile, 1: ToolSource}>  $tools
     * @return list<Violation>
     */
    public static function calls(array $tools): array
    {
        $violations = [];
        $rule = 'A tool calls no function or method that writes, sends, calls out or queries; it dispatches an allowed command through CommandBus and asks through QueryBus';

        // Method names are case-insensitive in PHP (`$page->Save()` writes as `$page->save()` does), so they are compared in lower case.
        $forbiddenMethods = array_map(strtolower(...), self::FORBIDDEN_METHODS);

        foreach ($tools as [, $source]) {
            foreach ($source->calls as $call) {
                $bus = $call['kind'] === 'static' && in_array($call['receiver'], self::BUSES, true);
                $forbidden = match ($call['kind']) {
                    'function' => in_array($call['name'], self::FORBIDDEN_FUNCTIONS, true),
                    default => ! $bus && in_array(strtolower($call['name']), $forbiddenMethods, true),
                };

                if ($forbidden) {
                    $violations[] = new Violation($source->path, $call['line'], $call['name'] . '()', $rule);
                }
            }
        }

        return $violations;
    }

    /**
     * Every tool class extends ConnectorTool (directly or through another class of the tools directory), a tool that is not abstract
     * declares its effect, has its description as an attribute, and never builds it at runtime.
     *
     * @param  list<array{0: SourceFile, 1: ToolSource}>  $tools
     * @return list<Violation>
     */
    public static function structure(array $tools): array
    {
        $violations = [];
        $parents = [];

        foreach ($tools as [, $source]) {
            if ($source->class !== null) {
                $parents[$source->class] = $source->parent;
            }
        }

        foreach ($tools as [, $source]) {
            if ($source->class === null) {
                $violations[] = new Violation($source->path, 1, 'no class', 'Every file in the tools directory declares a tool class');

                continue;
            }

            if ($source->class === self::BASE_CLASS) {
                continue;
            }

            if ( ! self::extendsBase($source->class, $parents)) {
                $violations[] = new Violation($source->path, 1, $source->class, 'Every tool extends ' . self::BASE_CLASS . ', which checks access, level and effect and writes the audit record');
            }

            if (in_array('description', $source->methods, true) || in_array('handle', $source->methods, true) || in_array('annotations', $source->methods, true)) {
                $violations[] = new Violation($source->path, 1, $source->class, 'A tool has a static description (the Description attribute), never builds it at runtime, and leaves handle() and annotations() to ' . self::BASE_CLASS);
            }

            if ($source->abstract) {
                continue;
            }

            if ( ! in_array('effect', $source->methods, true)) {
                $violations[] = new Violation($source->path, 1, $source->class, 'A tool declares its effect: effect() returns ConnectorEffect::Read or ConnectorEffect::Propose');
            }

            if ( ! $source->hasDescriptionAttribute) {
                $violations[] = new Violation($source->path, 1, $source->class, 'A tool has a static description: the Description attribute');
            }
        }

        return $violations;
    }

    /**
     * Reads every tool of the project: `app/Infrastructure/Mcp/Tools`, below the project root.
     *
     * @return list<array{0: SourceFile, 1: ToolSource}>
     */
    public static function scan(): array
    {
        $root = dirname(__DIR__, 3);
        $directory = $root . '/' . self::TOOLS_DIRECTORY;

        if ( ! is_dir($directory)) {
            // A missing directory must fail the rules loudly, never make them pass on nothing.
            throw new InvalidArgumentException(sprintf('%s is not a directory.', $directory));
        }

        $tools = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ( ! $file instanceof SplFileInfo || ! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $relative = self::TOOLS_DIRECTORY . '/' . substr($file->getPathname(), strlen($directory) + 1);
            $namespace = 'App\\' . str_replace('/', '\\', dirname(substr($relative, strlen('app/'))));

            $tools[] = [SourceFile::fromFile($file->getPathname(), $relative, $namespace), ToolSource::fromFile($file->getPathname(), $relative)];
        }

        usort($tools, static fn (array $left, array $right): int => strcmp($left[0]->path, $right[0]->path));

        return $tools;
    }

    /**
     * The commands a tool may dispatch, from tests/Support/AiConnector/allowed-commands.json (a template layer that brings tools merges
     * its commands into that file).
     *
     * @return list<string>
     */
    public static function allowedCommands(): array
    {
        $file = dirname(__DIR__) . '/AiConnector/allowed-commands.json';

        try {
            $data = json_decode((string) file_get_contents($file), true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException($file . ' is not valid JSON: ' . $exception->getMessage(), 0, $exception);
        }

        $commands = is_array($data) && is_array($data['commands'] ?? null) ? $data['commands'] : [];

        return array_values(array_filter($commands, is_string(...)));
    }

    /**
     * The models a tool may name, from tests/Support/AiConnector/allowed-models.json: the principal it acts as (the layer of the variant that
     * brings the principal merges its model into the file: `User` in the layer `users`, `Staff` in `lunar`). Everything else goes through an Application command or
     * query, so the rule stays strict until a layer names a principal.
     *
     * @return list<string>
     */
    public static function allowedModels(): array
    {
        $file = dirname(__DIR__) . '/AiConnector/allowed-models.json';

        try {
            $data = json_decode((string) file_get_contents($file), true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException($file . ' is not valid JSON: ' . $exception->getMessage(), 0, $exception);
        }

        $models = is_array($data) && is_array($data['models'] ?? null) ? $data['models'] : [];

        return array_values(array_filter($models, is_string(...)));
    }

    /** @param  list<Violation>  $violations */
    public static function describe(array $violations): string
    {
        return implode("\n", array_map(static fn (Violation $violation): string => (string) $violation, $violations));
    }

    /** @param  array<string, string|null>  $parents */
    private static function extendsBase(string $class, array $parents): bool
    {
        $seen = [];

        while (isset($parents[$class]) && ! in_array($class, $seen, true)) {
            $seen[] = $class;
            $parent = $parents[$class];
            $simple = substr((string) strrchr('\\' . $parent, '\\'), 1);

            if ($simple === self::BASE_CLASS) {
                return true;
            }

            $class = $simple;
        }

        return false;
    }

    /** `Namespace\Class (alias X)` is `Namespace\Class`. */
    private static function bare(string $name): string
    {
        return explode(' ', $name, 2)[0];
    }

    /** @param  list<string>  $namespaces */
    private static function within(string $name, array $namespaces): bool
    {
        $name = self::bare($name);

        foreach ($namespaces as $namespace) {
            if ($name === $namespace || str_starts_with($name, $namespace . '\\')) {
                return true;
            }
        }

        return false;
    }
}
