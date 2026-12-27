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
     * Picks the people out of the items: each `h-card` at any depth, once for each profile address, with its values reduced to text.
     *
     * @param  list<array<string, mixed>> $items The microformats items of the page
     * @return list<array<string, mixed>> The cards found, in page order, the first for each profile address
     */
    public static function in(array $items): array
    {
        $found = [];
        self::collect($items, $found);
        $cards = [];
        foreach ($found as $card) {
            $card = self::asText($card);
            $properties = $card['properties'] ?? null;
            $key = serialize(is_array($properties) ? ($properties['url'] ?? []) : []);
            $cards[$key] ??= $card;
        }

        return array_values($cards);
    }

    /**
     * The person to offer when the page describes nobody.
     *
     * @return array<string, mixed> A card with the title as its name and the address as its only profile address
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
     * The card with each value of the properties the form prints reduced to text: another site may nest a microformat in a card's `url`, `name`,
     * `nickname`, `photo` or `email`, and the parser then gives an array, which the template could only print as one.
     *
     * @param  array<string, mixed> $card A microformats `h-card` item
     * @return array<string, mixed> The same card, each value of those properties a string
     */
    private static function asText(array $card): array
    {
        if (!is_array($card['properties'] ?? null)) {
            return $card;
        }
        foreach (['url', 'name', 'nickname', 'photo', 'email'] as $property) {
            if (!isset($card['properties'][$property])) {
                continue;
            }
            $values = is_array($card['properties'][$property]) ? $card['properties'][$property] : [$card['properties'][$property]];
            $card['properties'][$property] = array_values(array_map(static fn (mixed $value): string => self::text($value), $values));
        }

        return $card;
    }

    /** A value as text: a string as it is; a nested item by its `value` when that is a string, else its first string `url` or `name`; else ''. */
    private static function text(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (!is_array($value)) {
            return '';
        }
        if (is_string($value['value'] ?? null)) {
            return $value['value'];
        }
        $properties = is_array($value['properties'] ?? null) ? $value['properties'] : [];
        foreach (['url', 'name'] as $property) {
            foreach (is_array($properties[$property] ?? null) ? $properties[$property] : [] as $candidate) {
                if (is_string($candidate)) {
                    return $candidate;
                }
            }
        }

        return '';
    }

    /**
     * Adds every `h-card` in the items, and in their children at any depth, to the list.
     *
     * @param array<int, mixed>          $items The microformats items to look through
     * @param list<array<string, mixed>> $out   The cards found so far; each one found is added to the end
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
