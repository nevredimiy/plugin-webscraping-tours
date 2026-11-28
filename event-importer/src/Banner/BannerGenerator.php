<?php

declare(strict_types=1);

namespace EventImporter\Banner;

use EventImporter\Normalization\NormalizedEvent;
use EventImporter\Settings\Settings;
use GdImage;
use RuntimeException;

/**
 * Simple event banner drawn with GD (no third-party photos): gradient background in the configured colours,
 * title (auto-sized, up to 3 lines), date range and city, optional brand line. Font: Liberation Sans
 * (bundled, OFL, Latin + Cyrillic).
 *
 * Images go to uploads/eia-banners/ and become media attachments; the same title + facts reuse the existing file.
 */
final class BannerGenerator
{
    private const FONT_BOLD    = 'assets/fonts/LiberationSans-Bold.ttf';
    private const FONT_REGULAR = 'assets/fonts/LiberationSans-Regular.ttf';
    private const META_KEY     = '_eia_banner_key';

    public function __construct(private readonly Settings $settings)
    {
    }

    public static function isSupported(): bool
    {
        return function_exists('imagecreatetruecolor') && function_exists('imagettftext') && function_exists('imagejpeg');
    }

    /**
     * Renders a banner and returns the JPEG bytes (used by the preview and by attachment()).
     */
    public function render(string $title, NormalizedEvent $event, string $lang): string
    {
        if (!self::isSupported()) {
            throw new RuntimeException('GD with FreeType support is required for banners.');
        }

        $w = max(400, min(3000, (int) $this->settings->get('banner.width', 1200)));
        $h = max(200, min(2000, (int) $this->settings->get('banner.height', 630)));
        $s = $w / 1200; // scale factor for sizes designed at 1200 px

        $img = imagecreatetruecolor($w, $h);
        if ($img === false) {
            throw new RuntimeException('Could not create image.');
        }
        imagealphablending($img, true);

        $from = $this->rgb((string) $this->settings->get('banner.color_from'), [11, 79, 108]);
        $to   = $this->rgb((string) $this->settings->get('banner.color_to'), [1, 186, 239]);
        $text = $this->rgb((string) $this->settings->get('banner.text_color'), [255, 255, 255]);

        $this->gradient($img, $w, $h, $from, $to);
        $this->decorate($img, $w, $h, $s);

        $bold    = EIA_DIR . self::FONT_BOLD;
        $regular = EIA_DIR . self::FONT_REGULAR;
        $white   = (int) imagecolorallocate($img, $text[0], $text[1], $text[2]);
        $soft    = (int) imagecolorallocatealpha($img, $text[0], $text[1], $text[2], 30);
        $margin  = (int) round(72 * $s);
        $maxW    = $w - 2 * $margin;

        // Brand line (top).
        $brand = trim((string) $this->settings->get('banner.brand_text'));
        if ($brand === '') {
            $brand = wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES);
        }
        if ($brand !== '') {
            imagettftext($img, 24 * $s, 0, $margin, (int) round(80 * $s), $soft, $regular, mb_strtoupper($this->fit($brand, $regular, 24 * $s, $maxW)));
        }

        // Title: largest size (66 -> 40) that fits in 3 lines.
        [$size, $lines] = $this->wrapToFit($title, $bold, $maxW, 66 * $s, 40 * $s, 3);
        $lineHeight = $size * 1.22;
        $blockH     = $lineHeight * count($lines);
        $y          = (int) round(($h - $blockH) / 2 + $size * 0.35 - 20 * $s);
        foreach ($lines as $line) {
            $y += (int) round($lineHeight);
            imagettftext($img, $size, 0, $margin, $y, $white, $bold, $line);
        }

        // Date · city (bottom).
        $date = DateLabel::range($event->start, $event->end, $event->hasStartTime, $lang);
        $city = DateLabel::city($event->city, $lang);
        $info = $city !== '' ? $date . '   ·   ' . $city : $date;
        $barY = $h - (int) round(118 * $s);
        imagefilledrectangle($img, $margin, $barY, $margin + (int) round(64 * $s), $barY + (int) round(6 * $s), $white);
        imagettftext($img, 32 * $s, 0, $margin, $h - (int) round(58 * $s), $white, $regular, $this->fit($info, $regular, 32 * $s, $maxW));

        ob_start();
        imagejpeg($img, null, max(50, min(95, (int) $this->settings->get('banner.quality', 88))));
        $bytes = (string) ob_get_clean();
        imagedestroy($img);

        return $bytes;
    }

    /**
     * Creates (or reuses) a media attachment with the banner and returns its ID.
     */
    public function attachment(int $eventId, string $lang, string $title, NormalizedEvent $event, int $parentPostId = 0): int
    {
        $key = sha1(implode('|', [$title, $lang, $event->start->format('c'), $event->end->format('c'), $event->city,
            wp_json_encode($this->settings->get('banner')), get_bloginfo('name')]));

        $existing = get_posts([
            'post_type'      => 'attachment',
            'post_status'    => 'inherit',
            'posts_per_page' => 1,
            'fields'         => 'ids',
            'meta_key'       => self::META_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery -- small set, indexed meta_key
            'meta_value'     => $key,           // phpcs:ignore WordPress.DB.SlowDBQuery
        ]);
        if ($existing !== []) {
            return (int) $existing[0];
        }

        $uploads = wp_upload_dir();
        if (!empty($uploads['error'])) {
            throw new RuntimeException('Uploads directory is not writable: ' . $uploads['error']);
        }
        $dir = trailingslashit($uploads['basedir']) . 'eia-banners';
        if (!wp_mkdir_p($dir)) {
            throw new RuntimeException('Could not create ' . $dir);
        }

        $filename = sprintf('event-%d-%s-%s.jpg', $eventId, sanitize_key($lang), substr($key, 0, 8));
        $path     = $dir . '/' . $filename;
        if (file_put_contents($path, $this->render($title, $event, $lang)) === false) {
            throw new RuntimeException('Could not write ' . $path);
        }

        $attachmentId = wp_insert_attachment([
            'post_mime_type' => 'image/jpeg',
            'post_title'     => $title,
            'post_status'    => 'inherit',
        ], $path, $parentPostId, true);
        if (is_wp_error($attachmentId)) {
            throw new RuntimeException($attachmentId->get_error_message());
        }

        require_once ABSPATH . 'wp-admin/includes/image.php';
        wp_update_attachment_metadata($attachmentId, wp_generate_attachment_metadata($attachmentId, $path));
        update_post_meta($attachmentId, self::META_KEY, $key);
        update_post_meta($attachmentId, '_wp_attachment_image_alt', $title);

        return (int) $attachmentId;
    }

    public static function isPluginBanner(int $attachmentId): bool
    {
        return get_post_meta($attachmentId, self::META_KEY, true) !== '';
    }

    /**
     * @param array{0: int, 1: int, 2: int} $fallback
     * @return array{0: int, 1: int, 2: int}
     */
    private function rgb(string $hex, array $fallback): array
    {
        if (!preg_match('/^#?([0-9a-f]{6})$/i', trim($hex), $m)) {
            return $fallback;
        }

        return [(int) hexdec(substr($m[1], 0, 2)), (int) hexdec(substr($m[1], 2, 2)), (int) hexdec(substr($m[1], 4, 2))];
    }

    /**
     * Smooth gradient: colours left -> right, plus a soft darkening towards the bottom
     * (depth, and more contrast for the date line).
     *
     * @param array{0: int, 1: int, 2: int} $from
     * @param array{0: int, 1: int, 2: int} $to
     */
    private function gradient(GdImage $img, int $w, int $h, array $from, array $to): void
    {
        for ($x = 0; $x < $w; $x++) {
            $t = $x / max(1, $w - 1);
            $c = (int) imagecolorallocate(
                $img,
                (int) round($from[0] + ($to[0] - $from[0]) * $t),
                (int) round($from[1] + ($to[1] - $from[1]) * $t),
                (int) round($from[2] + ($to[2] - $from[2]) * $t)
            );
            imageline($img, $x, 0, $x, $h - 1, $c);
        }
        for ($y = 0; $y < $h; $y++) {
            // GD alpha: 127 = transparent. Up to ~20% black at the bottom.
            $shade = (int) imagecolorallocatealpha($img, 0, 0, 0, 127 - (int) round(26 * $y / max(1, $h - 1)));
            imageline($img, 0, $y, $w - 1, $y, $shade);
        }
    }

    private function decorate(GdImage $img, int $w, int $h, float $s): void
    {
        $circle = (int) imagecolorallocatealpha($img, 255, 255, 255, 116);
        imagefilledellipse($img, (int) ($w * 0.92), (int) ($h * 0.12), (int) (420 * $s), (int) (420 * $s), $circle);
        imagefilledellipse($img, (int) ($w * 0.80), (int) ($h * 1.02), (int) (300 * $s), (int) (300 * $s), $circle);
    }

    /**
     * @return array{0: float, 1: list<string>} [font size, lines]
     */
    private function wrapToFit(string $text, string $font, int $maxWidth, float $maxSize, float $minSize, int $maxLines): array
    {
        for ($size = $maxSize; $size >= $minSize; $size -= 2) {
            $lines = $this->wrap($text, $font, $size, $maxWidth);
            if (count($lines) <= $maxLines) {
                return [$size, $lines];
            }
        }

        $lines = array_slice($this->wrap($text, $font, $minSize, $maxWidth), 0, $maxLines);
        $last  = count($lines) - 1;
        $lines[$last] = $this->fit($lines[$last] . '…', $font, $minSize, $maxWidth);

        return [$minSize, $lines];
    }

    /** @return list<string> */
    private function wrap(string $text, string $font, float $size, int $maxWidth): array
    {
        $lines = [];
        $line  = '';
        foreach (preg_split('/\s+/u', trim($text)) ?: [] as $word) {
            $candidate = $line === '' ? $word : $line . ' ' . $word;
            if ($line !== '' && $this->width($candidate, $font, $size) > $maxWidth) {
                $lines[] = $line;
                $line    = $word;
            } else {
                $line = $candidate;
            }
        }
        if ($line !== '') {
            $lines[] = $line;
        }

        return $lines;
    }

    /** Cuts text with an ellipsis so it fits in one line. */
    private function fit(string $text, string $font, float $size, int $maxWidth): string
    {
        if ($this->width($text, $font, $size) <= $maxWidth) {
            return $text;
        }
        $text = rtrim($text, '…');
        while ($text !== '' && $this->width($text . '…', $font, $size) > $maxWidth) {
            $text = mb_substr($text, 0, -1);
        }

        return rtrim($text) . '…';
    }

    private function width(string $text, string $font, float $size): int
    {
        $box = imagettfbbox($size, 0, $font, $text);

        return $box === false ? 0 : abs($box[2] - $box[0]);
    }
}
