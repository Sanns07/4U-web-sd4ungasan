<?php

namespace App\Console\Commands;

use App\Services\ImageOptimizerService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

class OptimizeImagesCommand extends Command
{
    protected $signature = 'images:optimize
                            {--disk=public : Nama disk storage yang akan diproses}
                            {--all : Sertakan folder public/image juga}';

    protected $description = 'Kompresi dan optimasi gambar yang ada di storage untuk mempercepat loading';

    public function handle(ImageOptimizerService $optimizer): int
    {
        if (! extension_loaded('gd')) {
            $this->error('Ekstensi PHP GD belum aktif. Silakan rebuild container docker terlebih dahulu.');

            return self::FAILURE;
        }

        $disk = (string) $this->option('disk');
        $this->info("Memeriksa file gambar di disk [{$disk}]...");

        $directories = ['school-logos', 'teachers', 'organization-members', 'posts/covers', 'posts/inline'];
        $filesToOptimize = [];

        foreach ($directories as $dir) {
            if (Storage::disk($disk)->exists($dir)) {
                $files = Storage::disk($disk)->allFiles($dir);
                foreach ($files as $file) {
                    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
                    if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
                        $filesToOptimize[] = $file;
                    }
                }
            }
        }

        if (empty($filesToOptimize)) {
            $this->info('Tidak ada gambar yang perlu dioptimasi di folder storage yang ditentukan.');
        } else {
            $this->info('Ditemukan '.count($filesToOptimize).' file gambar.');
            $totalOriginal = 0;
            $totalNew = 0;
            $optimizedCount = 0;

            foreach ($filesToOptimize as $file) {
                $origSize = Storage::disk($disk)->size($file);
                $totalOriginal += $origSize;

                $maxDim = str_contains($file, 'posts') ? 1600 : 800;
                $success = $optimizer->optimizeDiskFile($file, $disk, $maxDim, $maxDim, 82);

                $newSize = Storage::disk($disk)->size($file);
                $totalNew += $newSize;

                if ($success && $newSize < $origSize) {
                    $optimizedCount++;
                    $savedKb = round(($origSize - $newSize) / 1024, 1);
                    $this->line(" <info>✓</info> {$file} (hemat {$savedKb} KB)");
                } else {
                    $this->line(" <comment>•</comment> {$file} (sudah optimal / tidak berubah)");
                }
            }

            $savedTotalKb = round(($totalOriginal - $totalNew) / 1024, 1);
            $this->newLine();
            $this->info("Selesai! {$optimizedCount}/".count($filesToOptimize)." file berhasil dikompresi. Total hemat: {$savedTotalKb} KB.");
        }

        if ($this->option('all')) {
            $publicImagePath = public_path('image');
            if (File::isDirectory($publicImagePath)) {
                $this->info('Memeriksa folder public/image...');
                $publicFiles = File::files($publicImagePath);
                foreach ($publicFiles as $file) {
                    $ext = strtolower($file->getExtension());
                    if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
                        $origSize = $file->getSize();
                        $contents = File::get($file->getRealPath());
                        $img = @imagecreatefromstring($contents);
                        if ($img) {
                            $origW = imagesx($img);
                            $origH = imagesy($img);
                            $maxDim = 1600;
                            if ($origW > $maxDim || $origH > $maxDim) {
                                $ratio = min($maxDim / $origW, $maxDim / $origH);
                                $newW = (int) max(1, round($origW * $ratio));
                                $newH = (int) max(1, round($origH * $ratio));
                                $resized = imagecreatetruecolor($newW, $newH);
                                imagealphablending($resized, false);
                                imagesavealpha($resized, true);
                                imagecopyresampled($resized, $img, 0, 0, 0, 0, $newW, $newH, $origW, $origH);
                                imagedestroy($img);
                                $img = $resized;
                            }

                            ob_start();
                            if ($ext === 'png') {
                                imagealphablending($img, false);
                                imagesavealpha($img, true);
                                imagepng($img, null, 8);
                            } else {
                                imagejpeg($img, null, 82);
                            }
                            $newData = ob_get_clean();
                            imagedestroy($img);

                            if ($newData !== false && strlen($newData) < $origSize) {
                                File::put($file->getRealPath(), $newData);
                                $savedKb = round(($origSize - strlen($newData)) / 1024, 1);
                                $this->line(" <info>✓</info> public/image/{$file->getFilename()} (hemat {$savedKb} KB)");
                            }
                        }
                    }
                }
            }
        }

        return self::SUCCESS;
    }
}
