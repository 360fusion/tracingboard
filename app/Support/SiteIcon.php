<?php

namespace App\Support;

use App\Models\Club;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\PathTraversalDetected;

/**
 * A club website's tab icon: the icon the club chose, else its logo, else one drawn for it (the lodge's initial on
 * its theme colour, saved once on the public disk and drawn again when the name or theme colour changes).
 */
class SiteIcon
{
    private const FONT = 'vendor/dompdf/dompdf/lib/fonts/DejaVuSans-Bold.ttf';

    /**
     * The tab icon and the larger home-screen icon (the same picture when the club chose one).
     *
     * @return array{icon: string, touch_icon: string}
     */
    public static function forClub(Club $club): array
    {
        $own = self::ownUrl($club);

        if ($own !== null) {
            return ['icon' => $own, 'touch_icon' => $own];
        }

        $paths = self::generated($club);

        return ['icon' => url(Storage::disk('public')->url($paths[32])), 'touch_icon' => url(Storage::disk('public')->url($paths[180]))];
    }

    /**
     * The icon as a `favicon.ico` (a 32 px PNG inside an ICO file), for the root of a published version.
     */
    public static function ico(Club $club): string
    {
        $png = self::ownPng($club) ?? (string) Storage::disk('public')->get(self::generated($club)[32]);

        return pack('vvv', 0, 1, 1).pack('CCCCvvVV', 32, 32, 0, 0, 1, 32, strlen($png), 22).$png;
    }

    /**
     * The drawn icon's files on the public disk, drawing them first if the name or colour has changed.
     *
     * @return array{32: string, 180: string}
     */
    public static function generated(Club $club): array
    {
        $initial = self::initial((string) $club->name);
        $colour = SiteThemes::primaryColour($club);

        $folder = 'site-icons/'.$club->id;
        $stem = $folder.'/'.substr(md5($initial.$colour), 0, 12);
        $paths = [32 => $stem.'-32.png', 180 => $stem.'-180.png'];
        $disk = Storage::disk('public');

        if (! $disk->exists($paths[32]) || ! $disk->exists($paths[180])) {
            $disk->deleteDirectory($folder);

            foreach ($paths as $size => $path) {
                $disk->put($path, self::draw($initial, $colour, $size));
            }
        }

        return $paths;
    }

    /**
     * The letter that tells this lodge apart: "Lodge of Fraternity" and "The Wealden Lodge" give F and W, not L and T.
     */
    public static function initial(string $name): string
    {
        $common = ['the', 'lodge', 'chapter', 'of', 'no', 'and', 'st', 'saint'];
        $words = array_values(array_filter(preg_split('/[^\pL]+/u', $name) ?: [], fn (string $word) => $word !== '' && ! in_array(mb_strtolower($word), $common, true)));
        $word = $words[0] ?? '';

        return $word !== '' ? mb_strtoupper(mb_substr($word, 0, 1)) : 'L';
    }

    private static function ownUrl(Club $club): ?string
    {
        return SiteSeo::absoluteUrl($club->settings['site_icon_url'] ?? null) ?? SiteSeo::absoluteUrl($club->logo_url);
    }

    /**
     * The club's own icon (or logo) shrunk to 32 px, when it is an upload on this platform.
     */
    private static function ownPng(Club $club): ?string
    {
        $path = (string) parse_url((string) self::ownUrl($club), PHP_URL_PATH);

        if (! str_starts_with($path, '/storage/')) {
            return null;
        }

        try {
            $file = Storage::disk('public')->path(rawurldecode(substr($path, 9)));
        } catch (PathTraversalDetected) {
            return null;
        }

        $size = is_file($file) ? @getimagesize($file) : false;

        if (! $size || ! ImageDownscaler::fitsInMemory($size[0] * $size[1] * 4)) {
            return null;
        }

        $source = @imagecreatefromstring((string) file_get_contents($file));

        if (! $source) {
            return null;
        }

        $icon = imagecreatetruecolor(32, 32);
        imagealphablending($icon, false);
        imagesavealpha($icon, true);
        imagefill($icon, 0, 0, (int) imagecolorallocatealpha($icon, 0, 0, 0, 127));

        $scale = 32 / max($size[0], $size[1]);
        $width = max(1, (int) round($size[0] * $scale));
        $height = max(1, (int) round($size[1] * $scale));
        imagecopyresampled($icon, $source, intdiv(32 - $width, 2), intdiv(32 - $height, 2), 0, 0, $width, $height, $size[0], $size[1]);

        return self::png($icon);
    }

    private static function draw(string $initial, string $colour, int $size): string
    {
        [$red, $green, $blue] = array_map('hexdec', str_split(substr($colour, 1), 2));
        $image = imagecreatetruecolor($size, $size);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, $red, $green, $blue));

        // Dark letter on a light custom colour, white on the usual deep ones.
        $light = 0.299 * $red + 0.587 * $green + 0.114 * $blue > 160;
        $ink = (int) ($light ? imagecolorallocate($image, 17, 24, 39) : imagecolorallocate($image, 255, 255, 255));

        $font = base_path(self::FONT);
        $points = $size * 0.45;
        $box = (array) imagettfbbox($points, 0, $font, $initial);
        $x = (int) round(($size - ($box[2] - $box[0])) / 2 - $box[0]);
        $y = (int) round(($size - ($box[1] - $box[7])) / 2 - $box[7]);
        imagettftext($image, $points, 0, $x, $y, $ink, $font, $initial);

        return self::png($image);
    }

    private static function png(\GdImage $image): string
    {
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }
}
