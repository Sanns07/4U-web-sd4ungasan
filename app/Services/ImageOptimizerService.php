<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class ImageOptimizerService
{
    /**
     * Simpan file gambar yang diunggah dengan kompresi otomatis, penyesuaian dimensi,
     * auto-orientasi EXIF, dan konversi ke format modern WebP.
     *
     * Jika ekstensi GD belum tersedia atau file gagal diproses,
     * otomatis fallback menyimpan file asli secara aman tanpa error.
     */
    public function storeAndOptimize(
        UploadedFile $file,
        string $directory,
        int $maxWidth = 1600,
        int $maxHeight = 1600,
        int $quality = 82
    ): string {
        if (! extension_loaded('gd')) {
            Log::info('Ekstensi PHP GD tidak tersedia, menyimpan file asli tanpa kompresi.');

            return $this->storeRaw($file, $directory);
        }

        try {
            $realPath = $file->getRealPath();
            $contents = @file_get_contents($realPath);

            if ($contents === false || $contents === '') {
                return $this->storeRaw($file, $directory);
            }

            $image = @imagecreatefromstring($contents);

            if (! $image) {
                return $this->storeRaw($file, $directory);
            }

            // Normalisasi orientasi EXIF (misal foto dari kamera HP)
            $image = $this->autoRotateExif($image, $realPath);

            // Resizing jika ukuran gambar melebihi batas resolusi maksimal
            $image = $this->resizeIfNeeded($image, $maxWidth, $maxHeight);

            // Kompresi dan konversi
            $result = $this->encodeImage($image, $quality);
            imagedestroy($image);

            if (! $result) {
                return $this->storeRaw($file, $directory);
            }

            $filename = Str::random(40).'.'.$result['extension'];
            $relativePath = trim($directory, '/').'/'.$filename;

            Storage::disk('public')->put($relativePath, $result['data']);

            return $relativePath;
        } catch (Throwable $e) {
            Log::warning('Kompresi gambar gagal, fallback ke file asli.', ['error' => $e->getMessage()]);

            return $this->storeRaw($file, $directory);
        }
    }

    /**
     * Optimasi file gambar yang sudah ada di disk Storage secara in-place.
     */
    public function optimizeDiskFile(
        string $relativePath,
        string $disk = 'public',
        int $maxWidth = 1600,
        int $maxHeight = 1600,
        int $quality = 82
    ): bool {
        if (! extension_loaded('gd') || ! Storage::disk($disk)->exists($relativePath)) {
            return false;
        }

        try {
            $contents = Storage::disk($disk)->get($relativePath);
            $image = @imagecreatefromstring($contents);

            if (! $image) {
                return false;
            }

            $origSize = strlen($contents);
            $image = $this->resizeIfNeeded($image, $maxWidth, $maxHeight);

            $ext = strtolower(pathinfo($relativePath, PATHINFO_EXTENSION));
            ob_start();

            if ($ext === 'png') {
                imagealphablending($image, false);
                imagesavealpha($image, true);
                imagepng($image, null, 8);
            } elseif ($ext === 'webp' && function_exists('imagewebp')) {
                imagealphablending($image, true);
                imagesavealpha($image, true);
                imagewebp($image, null, $quality);
            } else {
                imagejpeg($image, null, $quality);
            }

            $newData = ob_get_clean();
            imagedestroy($image);

            if ($newData !== false && strlen($newData) < $origSize) {
                Storage::disk($disk)->put($relativePath, $newData);

                return true;
            }

            return false;
        } catch (Throwable $e) {
            Log::warning('Gagal mengoptimasi file di disk.', ['file' => $relativePath, 'error' => $e->getMessage()]);

            return false;
        }
    }

    private function autoRotateExif($image, string $path)
    {
        if (! function_exists('exif_read_data')) {
            return $image;
        }

        try {
            $exif = @exif_read_data($path);
            $orientation = $exif['Orientation'] ?? null;

            if ($orientation) {
                return match ((int) $orientation) {
                    3 => imagerotate($image, 180, 0),
                    6 => imagerotate($image, -90, 0),
                    8 => imagerotate($image, 90, 0),
                    default => $image,
                };
            }
        } catch (Throwable) {
            // Ignore error
        }

        return $image;
    }

    private function resizeIfNeeded($image, int $maxWidth, int $maxHeight)
    {
        $origWidth = imagesx($image);
        $origHeight = imagesy($image);

        if ($origWidth <= $maxWidth && $origHeight <= $maxHeight) {
            return $image;
        }

        $ratio = min($maxWidth / $origWidth, $maxHeight / $origHeight);
        $newWidth = (int) max(1, round($origWidth * $ratio));
        $newHeight = (int) max(1, round($origHeight * $ratio));

        $resized = imagecreatetruecolor($newWidth, $newHeight);
        imagealphablending($resized, false);
        imagesavealpha($resized, true);
        $transparent = imagecolorallocatealpha($resized, 0, 0, 0, 127);
        imagefilledrectangle($resized, 0, 0, $newWidth, $newHeight, $transparent);

        imagecopyresampled($resized, $image, 0, 0, 0, 0, $newWidth, $newHeight, $origWidth, $origHeight);
        imagedestroy($image);

        return $resized;
    }

    /**
     * @return array{data: string, extension: string}|null
     */
    private function encodeImage($image, int $quality): ?array
    {
        ob_start();

        if (function_exists('imagewebp')) {
            if (function_exists('imagepalettetotruecolor')) {
                imagepalettetotruecolor($image);
            }
            imagealphablending($image, true);
            imagesavealpha($image, true);
            imagewebp($image, null, $quality);
            $data = ob_get_clean();

            if ($data !== false && $data !== '') {
                return ['data' => $data, 'extension' => 'webp'];
            }
        }

        // Fallback ke JPEG jika WebP belum didukung oleh GD
        ob_start();
        imagejpeg($image, null, $quality);
        $data = ob_get_clean();

        if ($data !== false && $data !== '') {
            return ['data' => $data, 'extension' => 'jpg'];
        }

        return null;
    }

    private function storeRaw(UploadedFile $file, string $directory): string
    {
        $path = $file->store($directory, 'public');

        if (! is_string($path) || $path === '') {
            throw new RuntimeException('File gambar tidak dapat disimpan.');
        }

        return $path;
    }
}
