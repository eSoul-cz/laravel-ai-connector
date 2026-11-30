<?php

declare(strict_types=1);

namespace App\Domain\Catalogue;

/**
 * What an assistant's text becomes before it is proposed. A name, an SEO text or a plain attribute has no markup at all. A rich text
 * attribute (Lunar's `description`) keeps a short list of tags and no attribute but a safe `href`, because the shop prints it as HTML.
 * A person approves the text, but approval is no sanitiser: markup the assistant copied from a web page (a script, an event handler) never reaches the shop.
 */
final class TextCleaner
{
    private const array ALLOWED_TAGS = ['p', 'br', 'strong', 'b', 'em', 'i', 'u', 'ul', 'ol', 'li', 'h2', 'h3', 'h4', 'blockquote', 'a'];

    public static function plain(string $text): string
    {
        return trim(strip_tags(self::withoutActiveContent(self::lineEndings($text))));
    }

    public static function richText(string $text): string
    {
        $text = trim(self::lineEndings($text));

        if ($text === '') {
            return '';
        }

        if (preg_match('/<\/?[a-z][a-z0-9]*[\s>\/]/i', $text) !== 1) {
            return self::paragraphs($text);
        }

        $text = strip_tags(self::withoutActiveContent($text), '<' . implode('><', self::ALLOWED_TAGS) . '>');

        return trim((string) preg_replace_callback(
            '#<(/?)([a-z][a-z0-9]*)([^>]*)>#i',
            static fn (array $match): string => self::tag($match[1], strtolower($match[2]), $match[3]),
            $text,
        ));
    }

    /** Scripts, styles and the like go with what is inside them: their content is code, not text. */
    private static function withoutActiveContent(string $text): string
    {
        return (string) preg_replace('#<(script|style|iframe|object|embed|template)\b[^>]*>.*?</\1\s*>#is', '', $text);
    }

    private static function lineEndings(string $text): string
    {
        return str_replace(["\r\n", "\r"], "\n", $text);
    }

    /** A text without tags: blank lines separate paragraphs, a single line break stays one. */
    private static function paragraphs(string $text): string
    {
        $paragraphs = [];

        foreach (preg_split('/\n{2,}/', $text) ?: [] as $paragraph) {
            $paragraph = trim($paragraph);

            if ($paragraph !== '') {
                $paragraphs[] = '<p>' . str_replace("\n", '<br>', htmlspecialchars($paragraph, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) . '</p>';
            }
        }

        return implode('', $paragraphs);
    }

    private static function tag(string $closing, string $name, string $attributes): string
    {
        if ($closing === '/') {
            return $name === 'br' ? '' : "</{$name}>";
        }

        if ($name === 'a' && preg_match('/\bhref\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $attributes, $href) === 1) {
            $url = html_entity_decode(trim($href[2] ?? $href[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');

            if (preg_match('#^(https?://|mailto:|tel:|/(?!/)|\#)#i', $url) === 1) {
                return '<a href="' . htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">';
            }
        }

        return "<{$name}>";
    }
}
