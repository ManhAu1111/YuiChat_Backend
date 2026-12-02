<?php

namespace App\Console\Commands;

use App\Models\Sticker;
use App\Models\StickerPack;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

class ImportStickers extends Command
{
    protected $signature = 'stickers:import {path : Đường dẫn thư mục chứa gói sticker (có thể chứa manifest.json)}';

    protected $description = 'Nhập gói sticker từ thư mục bên ngoài vào storage/app/public/stickers và lưu vào MariaDB';

    public function handle(): int
    {
        $sourcePath = rtrim($this->argument('path'), '/');

        if (!File::isDirectory($sourcePath)) {
            $this->error("Thư mục không tồn tại: {$sourcePath}");
            return self::FAILURE;
        }

        $manifestPath = $sourcePath . '/manifest.json';
        $manifest = File::exists($manifestPath)
            ? json_decode(File::get($manifestPath), true)
            : [];

        $slug = $manifest['slug'] ?? Str::slug(basename($sourcePath));
        $name = $manifest['name'] ?? Str::title(str_replace(['-', '_'], ' ', basename($sourcePath)));
        $sortOrder = (int) ($manifest['sort_order'] ?? 0);

        $destDir = storage_path('app/public/stickers/' . $slug);
        File::ensureDirectoryExists($destDir);

        $pack = StickerPack::updateOrCreate(
            ['slug' => $slug],
            [
                'name'       => $name,
                'is_active'  => true,
                'sort_order' => $sortOrder,
            ]
        );

        $entries = $manifest['stickers'] ?? [];
        if (empty($entries)) {
            $files = collect(File::files($sourcePath))
                ->filter(fn ($f) => in_array(strtolower($f->getExtension()), ['webp', 'png', 'gif', 'jpg', 'jpeg', 'svg']))
                ->values();

            foreach ($files as $idx => $file) {
                $baseName = pathinfo($file->getFilename(), PATHINFO_FILENAME);
                $entries[] = [
                    'file'       => $file->getFilename(),
                    'code'       => Str::slug($baseName, '_'),
                    'keywords'   => explode(' ', str_replace(['-', '_'], ' ', $baseName)),
                    'sort_order' => $idx + 1,
                ];
            }
        }

        $importedCount = 0;
        $firstStickerUrl = null;

        foreach ($entries as $idx => $entry) {
            $filename = $entry['file'] ?? null;
            if (!$filename) {
                continue;
            }

            $srcFile = $sourcePath . '/' . $filename;
            if (!File::exists($srcFile)) {
                $this->warn("Bỏ qua file không tồn tại: {$srcFile}");
                continue;
            }

            $destFile = $destDir . '/' . $filename;
            File::copy($srcFile, $destFile);

            $imageUrl = 'storage/stickers/' . $slug . '/' . $filename;
            $format = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
            $code = $entry['code'] ?? Str::slug(pathinfo($filename, PATHINFO_FILENAME), '_');

            if ($firstStickerUrl === null) {
                $firstStickerUrl = $imageUrl;
            }

            Sticker::updateOrCreate(
                [
                    'pack_id' => $pack->id,
                    'code'    => $code,
                ],
                [
                    'image_url'  => $imageUrl,
                    'format'     => $format,
                    'keywords'   => $entry['keywords'] ?? [],
                    'sort_order' => (int) ($entry['sort_order'] ?? ($idx + 1)),
                ]
            );

            $importedCount++;
        }

        $thumbnailFile = $manifest['thumbnail'] ?? null;
        if ($thumbnailFile && File::exists($sourcePath . '/' . $thumbnailFile)) {
            File::copy($sourcePath . '/' . $thumbnailFile, $destDir . '/' . $thumbnailFile);
            $pack->thumbnail_url = 'storage/stickers/' . $slug . '/' . $thumbnailFile;
        } elseif ($firstStickerUrl) {
            $pack->thumbnail_url = $firstStickerUrl;
        }
        $pack->save();

        $this->info("Đã nhập thành công gói [{$pack->name}] ({$importedCount} sticker).");
        return self::SUCCESS;
    }
}
