<?php

namespace Tests\Unit\Media;

use App\Support\Images\UploadedImageDecoder;
use PHPUnit\Framework\TestCase;
use Tests\Support\StripsSourceComments;

/**
 * A small PNG must not cost a lot of memory. Its text and colour-profile parts are compressed, libpng
 * unpacks and keeps every one of them, and PHP's `memory_limit` does not count that memory.
 */
final class UploadedImageDecoderTest extends TestCase
{
    use StripsSourceComments;

    private static function png(\GdImage $image): string
    {
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    private static function chunk(string $type, string $data): string
    {
        return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    }

    /** The PNG with extra chunks straight after its header chunk, where ancillary chunks belong. */
    private static function with(string $png, string ...$chunks): string
    {
        $header = 8 + 12 + 13;

        return substr($png, 0, $header) . implode('', $chunks) . substr($png, $header);
    }

    private static function picture(int $side = 32): \GdImage
    {
        $image = imagecreatetruecolor($side, $side);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        for ($i = 0; $i < $side; $i++) {
            imageline($image, 0, $i, $side - 1, $i, imagecolorallocatealpha($image, ($i * 7) % 256, 90, 200, ($i * 3) % 128));
        }

        return $image;
    }

    public function test_only_the_picture_is_kept_and_it_is_the_same_picture(): void
    {
        $plain = self::png(self::picture());
        $dressed = self::with(
            $plain,
            self::chunk('tEXt', "Comment\0made by hand"),
            self::chunk('zTXt', "Comment\0\0" . gzcompress(str_repeat('a', 5000))),
            self::chunk('iCCP', "profile\0\0" . gzcompress(str_repeat('p', 5000))),
        );

        $this->assertSame(UploadedImageDecoder::pictureOnly($plain), UploadedImageDecoder::pictureOnly($dressed));
        $this->assertSame(self::png(self::picture()), self::png($this->withAlpha(UploadedImageDecoder::decode($dressed))));
    }

    public function test_a_palette_picture_keeps_its_transparent_colour(): void
    {
        $image = imagecreate(8, 8);
        $clear = imagecolorallocate($image, 1, 2, 3);
        imagecolorallocate($image, 200, 10, 10);
        imagecolortransparent($image, $clear);

        $decoded = UploadedImageDecoder::decode(self::png($image));
        $this->assertSame(127, imagecolorsforindex($decoded, imagecolorat($decoded, 0, 0))['alpha']);
    }

    public function test_other_files_and_broken_files_are_answered_not_thrown(): void
    {
        ob_start();
        imagejpeg(imagecreatetruecolor(5, 7));
        $jpeg = (string) ob_get_clean();
        $this->assertSame($jpeg, UploadedImageDecoder::pictureOnly($jpeg));
        $this->assertSame(7, imagesy(UploadedImageDecoder::decode($jpeg)));

        $png = self::png(self::picture());
        set_error_handler(static fn (): bool => true); // PHPUnit lists even the warnings the decoder silences.
        try {
            foreach (['text', substr($png, 0, 20), substr($png, 0, 40), substr($png, 0, 8) . "\xFF\xFF\xFF\xFFIHDR" . substr($png, 16)] as $broken) {
                $this->assertNull(UploadedImageDecoder::decode($broken), bin2hex(substr($broken, 0, 20)));
            }
        } finally {
            restore_error_handler();
        }
    }

    /**
     * PHP reads a PNG's size from the bytes where the header should be, without looking at what chunk
     * stands there. Another chunk in that place says "32 x 32" for a picture of any size.
     */
    public function test_a_png_cannot_claim_another_size_than_it_has(): void
    {
        $png = self::png(self::picture(600));
        $file = substr($png, 0, 8) . self::chunk('tEXt', pack('N2', 32, 32) . "\x08\x06\0\0\0") . substr($png, 8);
        $this->assertSame(32, getimagesizefromstring($file)[0], 'CONTROL: the false size is what PHP reports');

        set_error_handler(static fn (): bool => true);
        try {
            $this->assertNull(UploadedImageDecoder::decode($file));
        } finally {
            restore_error_handler();
        }
    }

    public function test_a_small_file_does_not_cost_a_lot_of_memory(): void
    {
        // Twenty 8 MB texts, 8 KB each in the file.
        $text = self::chunk('zTXt', "Comment\0\0" . gzcompress(str_repeat('a', 7900000), 9));
        $file = (string) tempnam(sys_get_temp_dir(), 'png');
        file_put_contents($file, self::with(self::png(self::picture(512)), ...array_fill(0, 20, $text)));
        try {
            $this->assertLessThan(400 * 1024, filesize($file));
            $nothing = $this->peakMegabytes('strlen', $file);
            // CONTROL: decoded as it was sent, the same file is expensive.
            $this->assertGreaterThan($nothing + 100, $this->peakMegabytes('imagecreatefromstring', $file));
            $this->assertLessThan($nothing + 20, $this->peakMegabytes(UploadedImageDecoder::class . '::decode', $file));
        } finally {
            unlink($file);
        }
    }

    public function test_nothing_else_in_the_application_decodes_a_png(): void
    {
        $root = dirname(__DIR__, 3);
        $found = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("{$root}/app", \FilesystemIterator::SKIP_DOTS)) as $file) {
            $path = substr(str_replace('\\', '/', $file->getPathname()), strlen($root) + 1);
            if (str_ends_with($path, '.php') && preg_match('/imagecreatefrom(?:string|png)/i', $this->sourceWithoutComments($path)) === 1) {
                $found[] = $path;
            }
        }

        $this->assertSame(['app/Support/Images/UploadedImageDecoder.php'], $found);
    }

    private function withAlpha(?\GdImage $image): \GdImage
    {
        $this->assertNotNull($image);
        imagealphablending($image, false);
        imagesavealpha($image, true);

        return $image;
    }

    /** Peak memory of a fresh process that gives the file's bytes to one function, native memory included. */
    private function peakMegabytes(string $function, string $file): int
    {
        $code = 'require $argv[1]; $kept = ($argv[2])(file_get_contents($argv[3]));'
            . 'preg_match("/VmHWM:\s+(\d+) kB/", file_get_contents("/proc/self/status"), $m); echo intdiv((int) $m[1], 1024);';
        $command = array_map('escapeshellarg', [PHP_BINARY, '-r', $code, dirname(__DIR__, 3) . '/vendor/autoload.php', $function, $file]);
        $peak = (int) shell_exec(implode(' ', $command));
        $this->assertGreaterThan(0, $peak, 'the memory of the child process was not measured.');

        return $peak;
    }
}
