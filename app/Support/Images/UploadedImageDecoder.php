<?php

namespace App\Support\Images;

/**
 * Decodes an uploaded picture without paying for the parts of the file that are not picture.
 *
 * A PNG may carry compressed text and colour-profile chunks. libpng inflates each one (up to 8 MB, a
 * thousand of them) and keeps them all while it decodes, outside PHP's `memory_limit`. MEASURED
 * 2026-12-22: a 155 KB file of 512x512 pixels cost 150 MB, so a 2 MiB one would cost about 2 GB, for
 * every store on the host. A limit on the pixels does not see it. Such a file is not refused: ordinary
 * design tools write these chunks. They are left out of what is decoded.
 *
 * It does not limit the size of the picture itself; the caller does that before decoding.
 */
final class UploadedImageDecoder
{
    private const PNG_SIGNATURE = "\x89PNG\r\n\x1a\n";

    /** The chunks that make the picture (PNG specification, critical chunks and `tRNS`). */
    private const PICTURE_CHUNKS = ['IHDR', 'PLTE', 'tRNS', 'IDAT', 'IEND'];

    public static function decode(string $bytes): ?\GdImage
    {
        return @imagecreatefromstring(self::pictureOnly($bytes)) ?: null;
    }

    public static function decodeFile(string $path): ?\GdImage
    {
        return self::decode((string) file_get_contents($path));
    }

    /** A PNG with nothing but its picture; any other file unchanged. */
    public static function pictureOnly(string $bytes): string
    {
        if (! str_starts_with($bytes, self::PNG_SIGNATURE)) {
            return $bytes;
        }
        // getimagesize() reads the size from the first chunk whatever its type is. A file that starts with another
        // chunk could show the caller a small size and then be opened as the large picture its header describes.
        if (substr($bytes, strlen(self::PNG_SIGNATURE) + 4, 4) !== 'IHDR') {
            return '';
        }

        $kept = self::PNG_SIGNATURE;
        $length = strlen($bytes);
        // Each chunk: 4 bytes of length, 4 of type, the data, 4 of checksum.
        for ($at = strlen(self::PNG_SIGNATURE); $at + 12 <= $length; $at += $size) {
            $size = unpack('N', $bytes, $at)[1] + 12;
            $type = substr($bytes, $at + 4, 4);
            if (in_array($type, self::PICTURE_CHUNKS, true)) {
                $kept .= substr($bytes, $at, $size);
            }
            if ($type === 'IEND') {
                break;
            }
        }

        return $kept;
    }
}
