<?php

namespace App\Services\Education;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class ResumableVideoUpload
{
    public function receive(int $admin, int $lesson, array $data, ?UploadedFile $chunk): array
    {
        $disk = Storage::disk('private');
        $directory = "video-imports/resumable/$admin/$lesson";
        $disk->makeDirectory($directory);
        $total = (int) $data['total'];
        $offset = (int) $data['offset'];
        $logical = $directory.'/'.$data['id'].'-'.$total.'.'.$data['extension'];
        $complete = $disk->path($logical);
        $partial = $complete.'.part';
        $lock = fopen($complete.'.lock', 'c');
        if ($lock === false) {
            throw new RuntimeException('Could not open the upload lock.');
        }

        try {
            if (! flock($lock, LOCK_EX)) {
                throw new RuntimeException('Could not lock the upload.');
            }

            clearstatcache();
            if (is_file($complete)) {
                return ['offset' => $total, 'path' => $logical];
            }

            $received = is_file($partial) ? (int) filesize($partial) : 0;
            if ($chunk !== null && $offset === $received) {
                $available = disk_free_space($disk->path($directory));
                if ($available === false || $available < 2 * $total - $received + 268435456) {
                    throw ValidationException::withMessages(['chunk' => 'Insufficient private storage to upload and import this video.']);
                }
                $bytes = (int) $chunk->getSize();
                if ($bytes < 1 || $bytes > $total - $received) {
                    throw ValidationException::withMessages(['chunk' => 'Chunk exceeds the declared video size.']);
                }
                $received += $this->append($partial, $chunk, $received, $bytes);
            }

            if ($received === $total) {
                $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($partial);
                if (! in_array($mime, ['video/mp4', 'video/quicktime', 'video/x-m4v', 'video/webm', 'video/x-matroska'], true)) {
                    throw ValidationException::withMessages(['chunk' => 'The completed file is not a supported video.']);
                }
                if (! rename($partial, $complete)) {
                    throw new RuntimeException('Could not finalize the uploaded video.');
                }

                return ['offset' => $received, 'path' => $logical];
            }

            return ['offset' => $received, 'path' => null];
        } finally {
            fclose($lock);
        }
    }

    private function append(string $partial, UploadedFile $chunk, int $offset, int $bytes): int
    {
        $input = fopen($chunk->getPathname(), 'rb');
        $output = fopen($partial, 'ab');
        try {
            if ($input === false || $output === false) {
                throw new RuntimeException('Could not open the upload chunk.');
            }
            $written = stream_copy_to_stream($input, $output);
            if ($written !== $bytes || ! fflush($output)) {
                ftruncate($output, $offset);
                throw new RuntimeException('Upload chunk was not saved completely.');
            }

            return $written;
        } finally {
            if (is_resource($input)) {
                fclose($input);
            }
            if (is_resource($output)) {
                fclose($output);
            }
        }
    }
}
