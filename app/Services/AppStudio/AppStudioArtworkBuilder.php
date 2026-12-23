<?php

namespace App\Services\AppStudio;

use App\Models\AppStudioAsset;
use App\Support\Images\UploadedImageDecoder;
use GdImage;

/**
 * Phase 07 App Builder — produces every icon, logo and launch image the White-Label template needs
 * from the few pictures a merchant uploads (TEMPLATE-CONTRACT.md section 6, `asset_slots.dart`).
 *
 * The generator only VALIDATES and places artwork: it wants 47 or more files of exact sizes and refuses
 * the export if one is missing. Nothing on the platform produced them before 2026-12-22.
 *
 * Every output is re-encoded from decoded pixels, so no byte of an uploaded file (metadata, trailing
 * data) reaches an app. Same input, same output: the files are content-addressed.
 */
final class AppStudioArtworkBuilder
{
    /** Pixels cost width x height to decode whatever the file size; a larger upload is refused, not decoded. */
    private const MAX_SIDE = 2048;

    private const MIN_ICON = 512;
    private const GOOD_ICON = 1024;
    private const MIN_LOGO = 256;

    /** A logo whose sample has more outline points than this is grain, not a shape: a coarser sample is used. */
    private const MAX_OUTLINE_POINTS = 60000;

    private const DENSITIES = ['mdpi' => 1.0, 'hdpi' => 1.5, 'xhdpi' => 2.0, 'xxhdpi' => 3.0, 'xxxhdpi' => 4.0];

    private const IOS_ICONS = [
        'Icon-App-20x20@1x.png' => 20, 'Icon-App-20x20@2x.png' => 40, 'Icon-App-20x20@3x.png' => 60,
        'Icon-App-29x29@1x.png' => 29, 'Icon-App-29x29@2x.png' => 58, 'Icon-App-29x29@3x.png' => 87,
        'Icon-App-40x40@1x.png' => 40, 'Icon-App-40x40@2x.png' => 80, 'Icon-App-40x40@3x.png' => 120,
        'Icon-App-50x50@1x.png' => 50, 'Icon-App-50x50@2x.png' => 100, 'Icon-App-57x57@1x.png' => 57,
        'Icon-App-57x57@2x.png' => 114, 'Icon-App-60x60@2x.png' => 120, 'Icon-App-60x60@3x.png' => 180,
        'Icon-App-72x72@1x.png' => 72, 'Icon-App-72x72@2x.png' => 144, 'Icon-App-76x76@1x.png' => 76,
        'Icon-App-76x76@2x.png' => 152, 'Icon-App-83.5x83.5@2x.png' => 167, 'Icon-App-1024x1024@1x.png' => 1024,
    ];

    /** Manifest slot => where its file or directory sits in the bundle. */
    private const PATHS = [
        'app_logo' => 'branding/logo.png',
        'app_logo_white' => 'branding/logo_white.png',
        'launch_mark' => 'branding/launch_mark.svg',
        'launcher_icon_android' => 'branding/launcher',
        'adaptive_icon_android' => 'branding/adaptive',
        'notification_icon_android' => 'branding/notification',
        'app_icon_ios' => 'branding/ios_icon',
        'splash_android' => 'branding/splash_android',
        'splash_ios' => 'branding/splash_ios',
        'onboarding_1' => 'branding/onboarding1.png',
        'onboarding_2' => 'branding/onboarding2.png',
        'onboarding_3' => 'branding/onboarding3.png',
    ];

    public function __construct(private readonly AppStudioAssetBlobs $blobs = new AppStudioAssetBlobs())
    {
    }

    /**
     * The manifest's `branding.assets`: every slot this class fills, plus the onboarding pictures the
     * merchant supplied.
     *
     * @param  array<int,string>  $sources
     * @return array<string,string>
     */
    public static function manifestPaths(array $sources): array
    {
        return array_filter(
            self::PATHS,
            static fn (string $slot) => ! str_starts_with($slot, 'onboarding_') || in_array($slot, $sources, true),
            ARRAY_FILTER_USE_KEY
        );
    }

    /**
     * What is wrong with the chosen pictures. An `error` here means {@see build()} would not run.
     *
     * @param  array<string,AppStudioAsset>  $sources
     * @return array<int,array{code:string,field:string,severity:string}>
     */
    public function inspect(array $sources): array
    {
        $issues = [];
        $add = function (string $code, string $field, string $severity = 'error') use (&$issues): void {
            $issues[] = ['code' => $code, 'field' => $field, 'severity' => $severity];
        };

        foreach ($sources as $slot => $asset) {
            if ((string) $asset->kind !== AppStudioAsset::KIND_IMAGE) {
                if ($this->blobs->read((string) $asset->storage_path, (string) $asset->sha256) === null) {
                    $add('asset_unavailable', $slot);
                }
                continue;
            }
            if (max((int) $asset->width, (int) $asset->height) > self::MAX_SIDE) {
                $add('image_too_large', $slot);
                continue;
            }
            // The logo that fell back to the icon is judged once, as a logo.
            $image = $this->open($asset);
            if ($image === null) {
                $add('image_unreadable', $slot);
                continue;
            }
            $width = imagesx($image);
            $height = imagesy($image);

            if ($slot === 'app_icon') {
                if ($width !== $height) {
                    $add('icon_not_square', $slot);
                } elseif ($width < self::MIN_ICON) {
                    $add('icon_too_small', $slot);
                } elseif ($width < self::GOOD_ICON) {
                    $add('icon_small', $slot, 'warning');
                }
            } elseif (str_starts_with($slot, 'onboarding_')) {
                if (max($width, $height) < 512) {
                    $add('image_too_small', $slot);
                }
            } elseif (! $this->isCutOut($image)) {
                // A white silhouette of a full rectangle is a white rectangle.
                $add('logo_needs_transparency', $slot);
            } elseif (max($width, $height) < self::MIN_LOGO) {
                $add('image_too_small', $slot);
            } elseif ($slot === 'app_logo' && $this->trace($this->trimmed($image)) === null) {
                // Hairlines, specks or a faint wash: the launch screen would open on nothing.
                $add('logo_no_shape', $slot);
            }
        }

        return $issues;
    }

    /**
     * Every file of the bundle. Slot names are `<manifest slot>/<file>`; a caller binds them to a revision.
     *
     * @param  array<string,AppStudioAsset>  $sources  already passed by {@see inspect()}
     * @return array<int,array{slot:string, path:string, bytes:string, media_type:string, width:?int, height:?int}>
     */
    public function build(array $sources, string $launchColor): array
    {
        $files = [];
        $png = function (string $slot, string $file, GdImage $image, bool $alpha = true) use (&$files): void {
            $files[] = [
                'slot' => $file === '' ? $slot : "{$slot}/{$file}",
                'path' => self::PATHS[$slot] . ($file === '' ? '' : "/{$file}"),
                'bytes' => $this->encode($image, $alpha),
                'media_type' => 'image/png',
                'width' => imagesx($image),
                'height' => imagesy($image),
            ];
        };

        $icon = $this->openOrFail($sources['app_icon']);
        $logo = $this->trimmed($this->openOrFail($sources['app_logo']));
        $white = isset($sources['app_logo_white'])
            ? $this->trimmed($this->openOrFail($sources['app_logo_white']))
            : $this->silhouette($logo, 255);
        // The launch screen is one flat colour: draw the mark in whichever of white/black reads on it.
        $onLaunch = $this->isDark($launchColor) ? $this->silhouette($logo, 255) : $this->silhouette($logo, 0);

        $cutOut = $this->isCutOut($icon);
        $iconBackground = $cutOut
            ? ($this->isMostlyWhite($icon) ? $this->rgb($launchColor) : [255, 255, 255])
            : $this->cornerColour($icon);

        $long = max(512, min(1024, max(imagesx($logo), imagesy($logo))));
        $png('app_logo', '', $this->scaledTo($logo, $long));
        $png('app_logo_white', '', $this->scaledTo($white, max(512, min(1024, max(imagesx($white), imagesy($white))))));

        $svg = $this->trace($logo) ?? throw new \RuntimeException('logo_no_shape');
        $files[] = ['slot' => 'launch_mark', 'path' => self::PATHS['launch_mark'], 'bytes' => $svg,
            'media_type' => 'image/svg+xml', 'width' => null, 'height' => null];

        foreach (self::DENSITIES as $density => $scale) {
            $side = (int) round(48 * $scale);
            $png('launcher_icon_android', "mipmap-{$density}/ic_launcher.png", $this->fitted($icon, $side, $side, $side, $side));

            // 108dp canvas of which the launcher shows the central 72dp, inner 66dp guaranteed.
            $side = (int) round(108 * $scale);
            $inner = (int) round(($cutOut ? 60 : 72) * $scale);
            $png('adaptive_icon_android', "mipmap-{$density}/ic_launcher_foreground.png",
                $this->fitted($icon, $side, $side, $inner, $inner, $iconBackground));

            $side = (int) round(24 * $scale);
            $inner = (int) round(22 * $scale);
            $png('notification_icon_android', "drawable-{$density}/notification_icon.png",
                $this->fitted($this->silhouette($logo, 255), $side, $side, $inner, $inner));

            [$w, $h] = [(int) round(118 * $scale), (int) round(158 * $scale)];
            $png('splash_android', "drawable-{$density}/launch_logo.png", $this->fitted($onLaunch, $w, $h, $w, $h));
            // Android 12 masks this one to a circle of two thirds of its side.
            $side = (int) round(240 * $scale);
            $inner = (int) round(112 * $scale);
            $png('splash_android', "drawable-{$density}/launch_icon.png", $this->fitted($onLaunch, $side, $side, $inner, $inner));
        }

        foreach (self::IOS_ICONS as $file => $side) {
            $inner = $cutOut ? (int) round($side * 0.8) : $side;
            $png('app_icon_ios', $file, $this->fitted($icon, $side, $side, $inner, $inner, $iconBackground), false);
        }
        foreach (['LaunchImage.png' => 1, 'LaunchImage@2x.png' => 2, 'LaunchImage@3x.png' => 3] as $file => $scale) {
            $png('splash_ios', $file, $this->fitted($onLaunch, 118 * $scale, 158 * $scale, 118 * $scale, 158 * $scale));
        }
        foreach (['onboarding_1', 'onboarding_2', 'onboarding_3'] as $slot) {
            if (isset($sources[$slot])) {
                $png($slot, '', $this->openOrFail($sources[$slot]));
            }
        }

        foreach (['firebase_android' => 'firebase/google-services.json', 'firebase_ios' => 'firebase/GoogleService-Info.plist'] as $slot => $path) {
            $files[] = [
                'slot' => $slot,
                'path' => $path,
                'bytes' => $this->blobs->read((string) $sources[$slot]->storage_path, (string) $sources[$slot]->sha256)
                    ?? throw new \RuntimeException('asset_unavailable'),
                'media_type' => (string) $sources[$slot]->media_type,
                'width' => null,
                'height' => null,
            ];
        }

        return $files;
    }

    private function openOrFail(AppStudioAsset $asset): GdImage
    {
        return $this->open($asset) ?? throw new \RuntimeException('asset_unavailable');
    }

    private function open(AppStudioAsset $asset): ?GdImage
    {
        $bytes = $this->blobs->read((string) $asset->storage_path, (string) $asset->sha256);
        // Read the size from the bytes about to be decoded, never from the row alone.
        $size = $bytes === null ? false : @getimagesizefromstring($bytes);
        if ($size === false || $size[0] < 1 || $size[1] < 1 || max($size[0], $size[1]) > self::MAX_SIDE) {
            return null;
        }
        $image = UploadedImageDecoder::decode($bytes);
        if ($image === null) {
            return null;
        }
        imagepalettetotruecolor($image);
        imagealphablending($image, false);
        imagesavealpha($image, true);

        return $image;
    }

    private function encode(GdImage $image, bool $alpha): string
    {
        imagesavealpha($image, $alpha);
        ob_start();
        imagepng($image, null, 9);

        return (string) ob_get_clean();
    }

    /** @param array{0:int,1:int,2:int}|null $background null = transparent */
    private function canvas(int $width, int $height, ?array $background = null): GdImage
    {
        $canvas = imagecreatetruecolor($width, $height);
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        [$r, $g, $b] = $background ?? [255, 255, 255];
        imagefill($canvas, 0, 0, imagecolorallocatealpha($canvas, $r, $g, $b, $background === null ? 127 : 0));

        return $canvas;
    }

    /** The picture, whole and undistorted, centred in a box on a canvas. */
    private function fitted(GdImage $image, int $width, int $height, int $boxWidth, int $boxHeight, ?array $background = null): GdImage
    {
        $canvas = $this->canvas($width, $height, $background);
        $scale = min($boxWidth / imagesx($image), $boxHeight / imagesy($image));
        $w = max(1, (int) round(imagesx($image) * $scale));
        $h = max(1, (int) round(imagesy($image) * $scale));
        $resized = $this->canvas($w, $h);
        imagecopyresampled($resized, $image, 0, 0, 0, 0, $w, $h, imagesx($image), imagesy($image));
        imagealphablending($canvas, $background !== null);
        imagecopy($canvas, $resized, intdiv($width - $w, 2), intdiv($height - $h, 2), 0, 0, $w, $h);

        return $canvas;
    }

    private function scaledTo(GdImage $image, int $longSide): GdImage
    {
        $scale = $longSide / max(imagesx($image), imagesy($image));
        $w = max(1, (int) round(imagesx($image) * $scale));
        $h = max(1, (int) round(imagesy($image) * $scale));

        return $this->fitted($image, $w, $h, $w, $h);
    }

    /** The same shape in one flat tone; transparency is untouched. */
    private function silhouette(GdImage $image, int $tone): GdImage
    {
        $copy = $this->canvas(imagesx($image), imagesy($image));
        imagecopy($copy, $image, 0, 0, 0, 0, imagesx($image), imagesy($image));
        $shift = $tone === 255 ? 255 : -255;
        imagefilter($copy, IMG_FILTER_COLORIZE, $shift, $shift, $shift, 0);

        return $copy;
    }

    /** The picture without its transparent margins, so a logo is sized by what is visible of it. */
    private function trimmed(GdImage $image): GdImage
    {
        [$sample, $scale] = $this->sample($image, 256);
        [$w, $h] = [imagesx($sample), imagesy($sample)];
        [$left, $top, $right, $bottom] = [$w, $h, -1, -1];
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                if (((imagecolorat($sample, $x, $y) >> 24) & 0x7F) < 120) {
                    $left = min($left, $x);
                    $right = max($right, $x);
                    $top = min($top, $y);
                    $bottom = max($bottom, $y);
                }
            }
        }
        if ($right < 0) {
            return $image;
        }
        $x = max(0, (int) floor(($left - 1) * $scale));
        $y = max(0, (int) floor(($top - 1) * $scale));
        $cw = min(imagesx($image) - $x, (int) ceil(($right - $left + 3) * $scale));
        $ch = min(imagesy($image) - $y, (int) ceil(($bottom - $top + 3) * $scale));
        $crop = $this->canvas($cw, $ch);
        imagecopy($crop, $image, 0, 0, $x, $y, $cw, $ch);

        return $crop;
    }

    /** @return array{0:GdImage,1:float} a copy at most $side long, and how many source pixels one of its pixels is */
    private function sample(GdImage $image, int $side): array
    {
        $scale = max(1.0, max(imagesx($image), imagesy($image)) / $side);
        $w = max(1, (int) ceil(imagesx($image) / $scale));
        $h = max(1, (int) ceil(imagesy($image) / $scale));
        $copy = $this->canvas($w, $h);
        imagecopyresampled($copy, $image, 0, 0, 0, 0, $w, $h, imagesx($image), imagesy($image));

        return [$copy, $scale];
    }

    /**
     * Is there a shape on a transparent ground: some of it see-through, some of it drawn? How much is
     * drawn is an average, so thin strokes still count after the picture has been made small.
     */
    private function isCutOut(GdImage $image): bool
    {
        [$sample] = $this->sample($image, 64);
        $total = imagesx($sample) * imagesy($sample);
        [$clear, $drawn] = [0, 0];
        for ($y = 0; $y < imagesy($sample); $y++) {
            for ($x = 0; $x < imagesx($sample); $x++) {
                $alpha = (imagecolorat($sample, $x, $y) >> 24) & 0x7F;
                $clear += $alpha > 100 ? 1 : 0;
                $drawn += 127 - $alpha;
            }
        }

        // Rounded corners alone are about 5% of a square; that is an icon, not a cut-out logo.
        return $clear >= $total * 0.08 && $drawn >= $total * 127 * 0.005;
    }

    private function isMostlyWhite(GdImage $image): bool
    {
        [$sample] = $this->sample($image, 64);
        [$solid, $light] = [0, 0];
        for ($y = 0; $y < imagesy($sample); $y++) {
            for ($x = 0; $x < imagesx($sample); $x++) {
                $c = imagecolorat($sample, $x, $y);
                if ((($c >> 24) & 0x7F) < 64) {
                    $solid++;
                    $light += min(($c >> 16) & 0xFF, ($c >> 8) & 0xFF, $c & 0xFF) > 225 ? 1 : 0;
                }
            }
        }

        return $solid > 0 && $light > $solid * 0.8;
    }

    /** @return array{0:int,1:int,2:int} the colour at the middle of the icon's top edge, its own ground */
    private function cornerColour(GdImage $image): array
    {
        $c = imagecolorat($image, intdiv(imagesx($image), 2), 1);

        return [($c >> 16) & 0xFF, ($c >> 8) & 0xFF, $c & 0xFF];
    }

    /** @return array{0:int,1:int,2:int} */
    private function rgb(string $hex): array
    {
        return array_map('hexdec', str_split(ltrim($hex, '#'), 2));
    }

    /** Does white read better than black on this colour (WCAG relative luminance)? */
    private function isDark(string $hex): bool
    {
        [$r, $g, $b] = array_map(static function (int $c): float {
            $c /= 255;

            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        }, $this->rgb($hex));
        $luminance = 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;

        return 1.05 / ($luminance + 0.05) >= ($luminance + 0.05) / 0.05;
    }

    /**
     * The logo's outline as one white even-odd path: the launch animation needs a vector. Null when no
     * sample gives a shape that can be drawn.
     */
    private function trace(GdImage $image): ?string
    {
        foreach ([[384, 0.8], [256, 0.9], [128, 1.0], [64, 1.0]] as [$side, $tolerance]) {
            [$sample] = $this->sample($image, $side);
            [$w, $h] = [imagesx($sample), imagesy($sample)];
            $inside = static fn (int $x, int $y): bool => $x >= 0 && $y >= 0 && $x < $w && $y < $h
                && ((imagecolorat($sample, $x, $y) >> 24) & 0x7F) < 64;

            // Directed edges around every solid cell, solid on the right; each closed walk is a contour.
            $next = [];
            for ($y = 0; $y < $h && count($next) <= self::MAX_OUTLINE_POINTS; $y++) {
                for ($x = 0; $x < $w; $x++) {
                    if (! $inside($x, $y)) {
                        continue;
                    }
                    if (! $inside($x, $y - 1)) {
                        $next["{$x},{$y}"][] = [$x + 1, $y];
                    }
                    if (! $inside($x + 1, $y)) {
                        $next[($x + 1) . ",{$y}"][] = [$x + 1, $y + 1];
                    }
                    if (! $inside($x, $y + 1)) {
                        $next[($x + 1) . ',' . ($y + 1)][] = [$x, $y + 1];
                    }
                    if (! $inside($x - 1, $y)) {
                        $next["{$x}," . ($y + 1)][] = [$x, $y];
                    }
                }
            }
            // Never true of the coarsest sample: 64 x 64 cells do not have that many corners.
            if (count($next) > self::MAX_OUTLINE_POINTS) {
                continue;
            }

            $path = '';
            foreach (array_keys($next) as $start) {
                while (isset($next[$start])) {
                    $key = $start;
                    $points = [];
                    do {
                        $points[] = array_map('intval', explode(',', $key));
                        $to = array_pop($next[$key]);
                        if ($next[$key] === []) {
                            unset($next[$key]);
                        }
                        $key = "{$to[0]},{$to[1]}";
                    } while ($key !== $start);

                    $points = $this->simplified($points, $tolerance);
                    if (count($points) > 2) {
                        $path .= 'M' . implode('L', array_map(static fn ($p) => "{$p[0]} {$p[1]}", $points)) . 'Z';
                    }
                }
            }

            $svg = "<svg xmlns=\"http://www.w3.org/2000/svg\" viewBox=\"0 0 {$w} {$h}\">"
                . "<path fill=\"#FFFFFF\" fill-rule=\"evenodd\" d=\"{$path}\"/></svg>\n";
            if ($path !== '' && strlen($svg) <= 128 * 1024) {
                return $svg;
            }
        }

        return null;
    }

    /**
     * Douglas-Peucker on a closed contour, split at the point farthest from its start.
     *
     * @param  array<int,array{0:int,1:int}>  $points
     * @return array<int,array{0:int,1:int}>
     */
    private function simplified(array $points, float $tolerance): array
    {
        $far = 0;
        $best = 0;
        foreach ($points as $i => $p) {
            $d = ($p[0] - $points[0][0]) ** 2 + ($p[1] - $points[0][1]) ** 2;
            if ($d > $best) {
                [$best, $far] = [$d, $i];
            }
        }
        $points[] = $points[0];
        $last = count($points) - 1;
        $keep = [0 => true, $far => true];
        $stack = [[0, $far], [$far, $last]];
        while ($stack !== []) {
            [$a, $b] = array_pop($stack);
            [$dx, $dy] = [$points[$b][0] - $points[$a][0], $points[$b][1] - $points[$a][1]];
            $length = hypot($dx, $dy);
            [$max, $at] = [$tolerance, null];
            for ($i = $a + 1; $i < $b; $i++) {
                [$px, $py] = [$points[$i][0] - $points[$a][0], $points[$i][1] - $points[$a][1]];
                $d = $length > 0 ? abs($dx * $py - $dy * $px) / $length : hypot($px, $py);
                if ($d > $max) {
                    [$max, $at] = [$d, $i];
                }
            }
            if ($at !== null) {
                $keep[$at] = true;
                $stack[] = [$a, $at];
                $stack[] = [$at, $b];
            }
        }
        ksort($keep);

        return array_values(array_intersect_key($points, $keep));
    }
}
