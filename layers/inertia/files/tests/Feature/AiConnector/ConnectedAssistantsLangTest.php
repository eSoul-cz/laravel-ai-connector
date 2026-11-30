<?php

declare(strict_types=1);

namespace Tests\Feature\AiConnector;

use Illuminate\Support\Arr;
use Tests\TestCase;

/**
 * The texts of the page are the `page` and `levels` groups of lang/<locale>/ai-connector.php (the Filament page reads the same ones), and
 * the page reads them through `t('ai-connector.page.…')`. A text that a locale lacks or a page asks for in vain shows as its key.
 */
final class ConnectedAssistantsLangTest extends TestCase
{
    public function test_both_locales_have_the_same_texts(): void
    {
        self::assertSame($this->keys('en'), $this->keys('cs'));
    }

    public function test_every_text_the_page_asks_for_exists(): void
    {
        $page = (string) file_get_contents(resource_path('js/pages/ai-connector/ConnectedAssistants.vue'));

        preg_match_all("/['\"`](ai-connector\\.(?:page|levels)\\.[a-z_]+)['\"`]/", $page, $matches);
        $keys = $matches[1];

        // The confirmation asks by a key made from the action (`t(`ai-connector.page.${…}`)`), and the level by the level.
        foreach (['revoke', 'revoke_client', 'switch_off'] as $action) {
            $keys[] = "ai-connector.page.{$action}_heading";
            $keys[] = "ai-connector.page.{$action}_description";
        }
        foreach (['read', 'propose'] as $level) {
            $keys[] = "ai-connector.levels.{$level}";
        }

        self::assertNotEmpty($keys);

        foreach (['en', 'cs'] as $locale) {
            $lines = Arr::dot(['ai-connector' => ['page' => trans('ai-connector.page', [], $locale), 'levels' => trans('ai-connector.levels', [], $locale)]]);

            foreach (array_unique($keys) as $key) {
                self::assertArrayHasKey($key, $lines, "The page asks for {$key}, which lang/{$locale}/ai-connector.php lacks.");
            }
        }
    }

    /** @return list<string> */
    private function keys(string $locale): array
    {
        /** @var array<string, mixed> $lines */
        $lines = require lang_path($locale . '/ai-connector.php');

        return array_keys(Arr::dot($lines));
    }
}
