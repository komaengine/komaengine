<?php

namespace App\Publishing;

use App\Media\Migration\MediaWriteFreeze;
use App\Models\Chapter;
use App\Models\Series;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

class BulkChapterUploadService
{
    public function __construct(protected ChapterUploadService $chapterUploads) {}

    /**
     * Store every chapter as one atomic batch. If any chapter fails, database
     * changes and files created for earlier chapters are removed.
     *
     * @param  array<int, array<string, mixed>>  $chapters
     * @return array<int, Chapter>
     */
    public function store(Series $series, array $chapters, ?User $uploader = null): array
    {
        app(MediaWriteFreeze::class)->assertWritable();

        $createdDirectories = [];

        try {
            return DB::transaction(function () use ($series, $chapters, $uploader, &$createdDirectories) {
                $created = [];

                foreach ($chapters as $attributes) {
                    $chapter = $this->chapterUploads->store(
                        $series,
                        [
                            'number' => $attributes['number'],
                            'title' => $attributes['title'] ?? null,
                            'scanlation_group' => $attributes['scanlation_group'] ?? null,
                            'language' => $attributes['language'] ?? null,
                        ],
                        $attributes['pages'],
                        false,
                        null,
                        $uploader,
                        watermark: false,
                    );

                    $createdDirectories[] = "pages/{$series->id}/{$chapter->id}";
                    $created[] = $chapter;
                }

                $this->chapterUploads->addWatermark($created);

                // Published last, so a plugin never announces a chapter that
                // goes away because a later one in the batch failed.
                foreach (array_values($chapters) as $index => $attributes) {
                    $created[$index] = $this->chapterUploads->publishOrSubmit(
                        $created[$index],
                        (bool) $attributes['publish'],
                        $attributes['publish_at'] ?? null,
                        $uploader,
                    );
                }

                return $created;
            });
        } catch (Throwable $exception) {
            try {
                $disk = Storage::disk('media');

                foreach ($createdDirectories as $directory) {
                    $disk->deleteDirectory($directory);
                }
            } catch (Throwable $cleanupError) {
                report($cleanupError);
            }

            throw $exception;
        }
    }
}
