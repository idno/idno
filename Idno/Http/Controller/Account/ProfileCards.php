<?php

declare(strict_types=1);

namespace Idno\Http\Controller\Account;

/**
 * The people a page describes, from its microformats items (pure): every `h-card`, at any depth, once for each profile address. A page that describes
 * nobody is offered as one person, named by the page's title and found at the address that was typed.
 */
final class ProfileCards
{
    /**
     * @param  list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    public static function in(array $items): array
    {
        $found = [];
        self::collect($items, $found);
        $cards = [];
        foreach ($found as $card) {
            $properties = $card['properties'] ?? null;
            $key = serialize(is_array($properties) ? ($properties['url'] ?? []) : []);
            $cards[$key] ??= $card;
        }

        return array_values($cards);
    }

    /**
     * The person to offer when the page describes nobody.
     *
     * @return array<string, mixed>
     */
    public static function fallback(string $title, string $url): array
    {
        return ['properties' => ['name' => [$title], 'photo' => [], 'email' => [], 'nickname' => [], 'url' => [$url]]];
    }

    /** The page's `<title>`, trimmed; '' when it has none. */
    public static function title(string $content): string
    {
        return preg_match('/<title>(.*)<\/title>/siU', $content, $matches) === 1 ? trim($matches[1], " \n") : '';
    }

    /**
     * @param array<int, mixed>                 $items
     * @param list<array<string, mixed>> $out
     */
    private static function collect(array $items, array &$out): void
    {
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            if (is_array($item['type'] ?? null) && in_array('h-card', $item['type'], true)) {
                $out[] = $item;
            }
            if (is_array($item['children'] ?? null)) {
                self::collect($item['children'], $out);
            }
        }
    }
}
