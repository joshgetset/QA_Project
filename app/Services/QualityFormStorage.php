<?php

namespace App\Services;

use App\Models\QualityFormDocument;
use GuzzleHttp\Psr7\LimitStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class QualityFormStorage
{
    private array $temporary = [];
    private array $officeFolders = [];
    private ?string $accessToken = null;

    public function usesDrive(): bool
    {
        return (bool) config('quality_forms.drive.folder_id');
    }

    public function driveId(string $location): ?string
    {
        return preg_match('/^drive:([A-Za-z0-9_-]+)$/D', $location, $match) ? $match[1] : null;
    }

    public function path(string $location): string
    {
        $id = $this->driveId($location);
        if ($id === null) {
            return Storage::disk('local')->path($location);
        }
        if (isset($this->temporary[$id])) {
            return $this->temporary[$id];
        }

        $path = tempnam(sys_get_temp_dir(), 'qf-drive-');
        if ($path === false) {
            throw new RuntimeException('Could not stage the Quality Form.');
        }
        try {
            $this->client()->sink($path)->get('https://www.googleapis.com/drive/v3/files/'.$id, [
                'alt' => 'media', 'supportsAllDrives' => 'true',
            ])->throw();
        } catch (\Throwable $exception) {
            unlink($path);
            throw $exception;
        }
        return $this->rememberTemporary($id, $path);
    }

    public function openPreviewPdf(string $id, ?string $range): Response
    {
        abort_unless($this->driveId('drive:'.$id) !== null, 404);
        $client = $this->client()->accept('application/pdf')->withOptions(['stream' => true]);
        if ($range !== null && preg_match('/^bytes=(?:\d+-\d*|-\d+)$/D', $range)) {
            $client->withHeaders(['Range' => $range]);
        }

        return $client->get('https://www.googleapis.com/drive/v3/files/'.$id, [
            'alt' => 'media', 'supportsAllDrives' => 'true',
        ]);
    }

    public function releasePreviewSource(string $location): void
    {
        $id = $this->driveId($location);
        if ($id !== null && isset($this->temporary[$id])) {
            unlink($this->temporary[$id]);
            unset($this->temporary[$id]);
        }
    }

    private function rememberTemporary(string $id, string $path): string
    {
        $this->temporary[$id] = $path;
        app()->terminating(static fn () => is_file($path) ? unlink($path) : null);

        return $path;
    }

    public function upload($stream, string $filename, string $officeCode): string
    {
        $size = fstat($stream)['size'];
        $hash = hash_init('md5');
        rewind($stream);
        hash_update_stream($hash, $stream);
        $checksum = hash_final($hash);
        rewind($stream);
        $mime = match (strtolower(pathinfo($filename, PATHINFO_EXTENSION))) {
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'doc' => 'application/msword',
            'pdf' => 'application/pdf',
        };

        $folder = $this->officeFolder($officeCode);
        $uploadUrl = $this->client()->withHeaders([
            'X-Upload-Content-Type' => $mime,
            'X-Upload-Content-Length' => (string) $size,
        ])->post('https://www.googleapis.com/upload/drive/v3/files?uploadType=resumable&supportsAllDrives=true&fields=id,size,md5Checksum', [
            'name' => $filename,
            'parents' => [$folder],
        ])->throw()->header('Location');
        if (parse_url($uploadUrl, PHP_URL_SCHEME) !== 'https' || parse_url($uploadUrl, PHP_URL_HOST) !== 'www.googleapis.com') {
            throw new RuntimeException('Google Drive returned an invalid upload URL.');
        }

        $stored = $this->transfer($uploadUrl, $stream, $size, $mime);
        $id = $stored->json('id');
        if (! is_string($id) || $this->driveId('drive:'.$id) === null) {
            throw new RuntimeException('Google Drive did not return a stored file ID.');
        }
        $location = 'drive:'.$id;
        if ((int) $stored->json('size') !== $size || ! hash_equals($checksum, (string) $stored->json('md5Checksum'))) {
            $this->discard($location);
            throw new RuntimeException('The Drive upload did not match the original file.');
        }

        return $location;
    }

    public function update(string $location, $stream): void
    {
        $id = $this->driveId($location);
        if ($id === null) {
            throw new RuntimeException('The Quality Form is not stored in Google Drive.');
        }
        $size = fstat($stream)['size'] ?? null;
        if (! is_int($size) || $size < 1) {
            throw new RuntimeException('The branded Word file is empty or unreadable.');
        }
        $hash = hash_init('md5');
        rewind($stream);
        hash_update_stream($hash, $stream);
        $checksum = hash_final($hash);
        rewind($stream);
        $mime = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
        $url = 'https://www.googleapis.com/upload/drive/v3/files/'.$id
            .'?uploadType=resumable&supportsAllDrives=true&fields=id,size,md5Checksum';
        $uploadUrl = $this->client()->withHeaders([
            'X-Upload-Content-Type' => $mime,
            'X-Upload-Content-Length' => (string) $size,
        ])->patch($url, [])->throw()->header('Location');
        if (parse_url($uploadUrl, PHP_URL_SCHEME) !== 'https' || parse_url($uploadUrl, PHP_URL_HOST) !== 'www.googleapis.com') {
            throw new RuntimeException('Google Drive returned an invalid update URL.');
        }

        $updated = $this->transfer($uploadUrl, $stream, $size, $mime);
        if ($updated->json('id') !== $id || (int) $updated->json('size') !== $size
            || ! hash_equals($checksum, (string) $updated->json('md5Checksum'))) {
            throw new RuntimeException('The updated Drive file did not match the branded Word document.');
        }
    }

    private function transfer(string $url, $stream, int $size, string $mime): Response
    {
        $body = Utils::streamFor($stream);
        $offset = 0;
        $checkStatus = false;
        for ($attempt = 0; $attempt < 6; $attempt++) {
            $client = $this->client()->withOptions(['expect' => false]);
            try {
                $response = $checkStatus
                    ? $client->withHeaders(['Content-Length' => '0', 'Content-Range' => "bytes */{$size}"])
                        ->withBody('', $mime)->put($url)
                    : $client->withHeaders([
                        'Content-Length' => (string) ($size - $offset),
                        'Content-Range' => 'bytes '.$offset.'-'.($size - 1).'/'.$size,
                    ])->withBody(new LimitStream($body, $size - $offset, $offset), $mime)->put($url);
            } catch (ConnectionException) {
                $checkStatus = true;
                usleep(250000);
                continue;
            }

            if ($response->successful()) {
                return $response;
            }
            if ($response->status() === 308) {
                $range = $response->header('Range');
                $offset = preg_match('/^bytes=0-(\d+)$/D', (string) $range, $match) ? (int) $match[1] + 1 : 0;
                $checkStatus = $offset >= $size;
                continue;
            }
            if ($response->serverError() || $response->status() === 429) {
                $checkStatus = true;
                usleep(250000);
                continue;
            }
            $response->throw();
            break;
        }

        throw new RuntimeException('The Google Drive upload did not complete after retrying.');
    }

    private function officeFolder(string $officeCode): string
    {
        if (isset($this->officeFolders[$officeCode])) {
            return $this->officeFolders[$officeCode];
        }

        return $this->officeFolders[$officeCode] = $this->resolveOfficeFolder($officeCode, true);
    }

    public function renameOfficeFolder(string $officeCode): ?string
    {
        return $this->resolveOfficeFolder($officeCode, false);
    }

    private function resolveOfficeFolder(string $officeCode, bool $create): ?string
    {
        $label = config('quality_forms.offices')[$officeCode] ?? null;
        $parent = (string) config('quality_forms.drive.folder_id');
        if (! is_string($label) || ! preg_match('/^[A-Za-z0-9_-]+$/D', $parent)) {
            throw new RuntimeException('The Quality Forms office or destination folder is invalid.');
        }

        $lock = 'qf-drive-office:'.hash('sha256', $parent.':'.$officeCode);
        $name = $officeCode.'_'.($officeCode === '4' ? 'REGISTRATION_ENROLMENT' : strtoupper($label));
        $aliases = array_unique([$name, $label, strtoupper($label), $officeCode.'_'.strtoupper($label)]);
        if ($officeCode === '4') {
            $aliases[] = 'REGISTRATION_ENROLMENT';
        }
        $names = implode(' or ', array_map(
            static fn (string $alias) => "name='".addcslashes($alias, "\\'")."'",
            $aliases,
        ));

        return Cache::lock($lock, 150)->block(15, function () use ($name, $names, $parent, $create) {
            $response = $this->client()->get('https://www.googleapis.com/drive/v3/files', [
                'q' => "'{$parent}' in parents and trashed=false and mimeType='application/vnd.google-apps.folder' and ({$names})",
                'fields' => 'nextPageToken,files(id,name,capabilities(canAddChildren)),incompleteSearch',
                'supportsAllDrives' => 'true',
                'includeItemsFromAllDrives' => 'true',
            ])->throw();
            if ($response->json('incompleteSearch')) {
                throw new RuntimeException('Google Drive could not complete the office folder lookup.');
            }
            $folders = $response->json('files', []);
            if (count($folders) > 1 || $response->json('nextPageToken')) {
                throw new RuntimeException("Multiple Drive folders match {$name}.");
            }
            $id = $folders[0]['id'] ?? null;
            if ($id === null) {
                if (! $create) {
                    return null;
                }
                $id = $this->client()->post('https://www.googleapis.com/drive/v3/files?supportsAllDrives=true&fields=id', [
                    'name' => $name,
                    'mimeType' => 'application/vnd.google-apps.folder',
                    'parents' => [$parent],
                ])->throw()->json('id');
            } elseif ($create && ($folders[0]['capabilities']['canAddChildren'] ?? false) !== true) {
                throw new RuntimeException('QAMS cannot upload to the existing office folder.');
            }

            if (! is_string($id) || $this->driveId('drive:'.$id) === null) {
                throw new RuntimeException('Google Drive did not return an office folder ID.');
            }
            if ($folders !== [] && $folders[0]['name'] !== $name) {
                $this->client()->patch('https://www.googleapis.com/drive/v3/files/'.$id.'?supportsAllDrives=true', [
                    'name' => $name,
                ])->throw();
            }

            return $id;
        });
    }

    public function discard(string $location): void
    {
        $id = $this->driveId($location);
        if ($id !== null) {
            $this->client()->patch('https://www.googleapis.com/drive/v3/files/'.$id.'?supportsAllDrives=true', ['trashed' => true])->throw();
        }
    }

    public function syncCatalog(QualityFormDocument $document): void
    {
        $id = $this->driveId($document->storage_path);
        if ($id === null) {
            return;
        }
        DB::connection('qams_warehouse')->table('quality_form_document_catalog')->updateOrInsert(
            ['document_id' => $document->id],
            [
                'drive_file_id' => $id,
                'drive_url' => 'https://drive.google.com/open?id='.$id,
                'current_drive_file_id' => $this->driveId($document->currentStoragePath()) ?? $id,
                'filename' => $document->filename,
                'source_folder' => $document->source_folder,
                'office_code' => $document->office_code,
                'status' => $document->status,
                'sha256' => $document->sha256,
                'size' => $document->size,
                'imported_by' => $document->imported_by,
                'created_at' => $document->created_at,
                'updated_at' => $document->updated_at,
                'deleted_at' => $document->deleted_at,
            ],
        );
    }

    private function client(): PendingRequest
    {
        $stored = Storage::disk('local')->get('quality-forms-drive/connection.enc');
        if (! is_string($stored)) {
            throw new RuntimeException('Quality Forms Google Drive authorization is missing.');
        }
        $connection = json_decode(Crypt::decryptString($stored), true, 512, JSON_THROW_ON_ERROR);
        if (($connection['folder_id'] ?? null) !== config('quality_forms.drive.folder_id')) {
            throw new RuntimeException('Google Drive authorization does not match the destination folder.');
        }
        if ($this->accessToken === null) {
            $cacheKey = 'qf-drive-access:'.hash('sha256', $stored.config('services.google.client_id'));
            $cached = Cache::get($cacheKey);
            $authorization = $cached === null ? Http::asForm()->timeout(15)->post('https://oauth2.googleapis.com/token', [
                'client_id' => config('services.google.client_id'),
                'client_secret' => config('services.google.client_secret'),
                'grant_type' => 'refresh_token',
                'refresh_token' => $connection['refresh_token'],
            ])->throw()->json() : null;
            $token = $cached === null ? ($authorization['access_token'] ?? null) : Crypt::decryptString($cached);
            if (! is_string($token) || $token === '') {
                throw new RuntimeException('Google Drive authorization could not be refreshed.');
            }
            $ttl = (int) ($authorization['expires_in'] ?? 0) - 120;
            if ($ttl > 0) {
                Cache::put($cacheKey, Crypt::encryptString($token), $ttl);
            }
            $this->accessToken = $token;
        }
        $client = Http::withToken($this->accessToken)->acceptJson()->timeout(60)->withoutRedirecting();
        if (! empty($connection['resource_key'])) {
            $client->withHeaders(['X-Goog-Drive-Resource-Keys' => $connection['folder_id'].'/'.$connection['resource_key']]);
        }

        return $client;
    }
}
