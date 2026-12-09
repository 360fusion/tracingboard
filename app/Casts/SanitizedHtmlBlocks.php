<?php

namespace App\Casts;

use App\Support\BlockNormaliser;
use App\Support\RichTextSanitizer;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Array cast that sanitises the rich-text keys inside a block structure.
 *
 * Page and post blocks are stored as JSON and their `content` is rendered with
 * v-html, so the nested values need the same treatment as a plain HTML column.
 *
 * @implements CastsAttributes<array<int|string, mixed>|null, array<int|string, mixed>|string|null>
 */
class SanitizedHtmlBlocks implements CastsAttributes
{
    /**
     * Block keys whose values are rendered as HTML.
     */
    private const HTML_KEYS = ['content', 'html', 'body', 'answer'];

    /**
     * Block fields rendered into href/src attributes; only safe URL schemes are kept.
     */
    private const URL_KEYS = ['url', 'cta_link', 'link', 'href', 'src', 'image_url', 'cta_url', 'cover_url', 'button_url', 'button2_url', 'bg_image', 'side_image_url', 'cta2_link', 'back_url'];

    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        if ($value === null) {
            return null;
        }

        $decoded = json_decode((string) $value, true);

        if (! is_array($decoded)) {
            return null;
        }

        // Blocks saved before every block had an id (starter pages, old pages): each gets a stable one from its place, so
        // two forms or news lists on a page never share state and their fields' ids are not "...-undefined".
        if (array_is_list($decoded)) {
            foreach ($decoded as $index => $block) {
                if (is_array($block) && ! isset($block['id'])) {
                    $decoded[$index]['id'] = 'b'.$index;
                }
            }
        }

        return $decoded;
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        if (! is_array($value)) {
            return null;
        }

        return json_encode($this->sanitizeRecursively($value));
    }

    /**
     * @param  array<int|string, mixed>  $blocks
     * @return array<int|string, mixed>
     */
    private function sanitizeRecursively(array $blocks): array
    {
        foreach ($blocks as $key => $value) {
            // Text and address fields hold text. Anything else there (a list, say) would skip the checks below and
            // still be written to the page, so it is emptied.
            if ((in_array($key, self::HTML_KEYS, true) || in_array($key, self::URL_KEYS, true)) && $value !== null && ! is_string($value)) {
                $blocks[$key] = '';

                continue;
            }

            if (is_array($value)) {
                $blocks[$key] = $this->sanitizeRecursively($value);

                continue;
            }

            if (is_string($value) && in_array($key, self::HTML_KEYS, true)) {
                $blocks[$key] = RichTextSanitizer::sanitize($value);
            }

            if (is_string($value) && in_array($key, self::URL_KEYS, true) && ! $this->isSafeUrl($value)) {
                $blocks[$key] = '';
            }
        }

        if (is_string($blocks['type'] ?? null)) {
            $blocks = BlockNormaliser::normalise($blocks);
        }

        return $blocks;
    }

    private function isSafeUrl(string $url): bool
    {
        $url = trim($url);

        if ($url === '' || str_starts_with($url, '/') || str_starts_with($url, '#')) {
            return ! str_starts_with($url, '//') || preg_match('#^//[a-z0-9]#i', $url) === 1;
        }

        return preg_match('#^(https?://|mailto:|tel:)#i', $url) === 1
            || preg_match('#^[a-z0-9][a-z0-9/_\-.?=&\#%]*$#i', $url) === 1;
    }
}
