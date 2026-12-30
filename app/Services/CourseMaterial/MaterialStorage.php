<?php

namespace App\Services\CourseMaterial;

use App\Exceptions\AppException;
use App\Support\Storage\R2Config;
use App\Support\Storage\StorageError;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use Closure;
use DateTimeInterface;
use GuzzleHttp\Psr7\Request;
use Illuminate\Support\Facades\Storage;
use Throwable;

use function Aws\serialize;

/**
 * The files of course materials in the private R2 bucket. Files go between
 * the phones and R2 directly; the API only signs links and looks at them.
 */
class MaterialStorage
{
    private const HTTP = ['connect_timeout' => 5, 'timeout' => 20];

    /**
     * A link the app can PUT the file to, with the headers it must send. Only
     * a file of exactly this type and size is accepted.
     *
     * @return array{url: string, headers: array<string, string>}
     */
    public function uploadUrl(string $key, string $mimeType, int $size, DateTimeInterface $until): array
    {
        return $this->run(function (S3Client $s3, string $bucket) use ($key, $mimeType, $size, $until) {
            $uri = serialize($s3->getCommand('PutObject', ['Bucket' => $bucket, 'Key' => $key]))->getUri();
            // In alphabetical order, as the names of signed headers must be.
            $request = new Request('PUT', $uri, ['Content-Length' => (string) $size, 'Content-Type' => $mimeType, 'Host' => $uri->getAuthority()]);
            $signed = (new UploadSignature('s3', $s3->getRegion()))->presign($request, $s3->getCredentials()->wait(), $until);

            return ['url' => (string) $signed->getUri(), 'headers' => ['Content-Type' => $mimeType]];
        });
    }

    /** A link to download the file under the given name. */
    public function downloadUrl(string $key, string $filename, string $mimeType, DateTimeInterface $until): string
    {
        return $this->run(function (S3Client $s3, string $bucket) use ($key, $filename, $mimeType, $until) {
            $ascii = preg_replace('/[^A-Za-z0-9._ -]/', '_', $filename);

            return (string) $s3->createPresignedRequest($s3->getCommand('GetObject', [
                'Bucket' => $bucket,
                'Key' => $key,
                'ResponseContentType' => $mimeType,
                'ResponseContentDisposition' => "attachment; filename=\"{$ascii}\"; filename*=UTF-8''" . rawurlencode($filename),
            ]), $until)->getUri();
        });
    }

    /** The stored file, or null when there is none. */
    public function describe(string $key): ?StoredObject
    {
        return $this->run(function (S3Client $s3, string $bucket) use ($key) {
            try {
                $head = $s3->headObject(['Bucket' => $bucket, 'Key' => $key, '@http' => self::HTTP]);
            } catch (S3Exception $e) {
                if ($e->getStatusCode() === 404) {
                    return null;
                }
                throw $e;
            }

            return new StoredObject((int) $head['ContentLength'], strtolower(trim(explode(';', (string) $head['ContentType'])[0])), (string) $head['ETag']);
        });
    }

    /** Some bytes of the file as it was described; fails if it has changed since. */
    public function read(string $key, string $etag, int $offset, int $length): string
    {
        return $this->run(fn (S3Client $s3, string $bucket) => (string) $s3->getObject([
            'Bucket' => $bucket,
            'Key' => $key,
            'IfMatch' => $etag,
            'Range' => sprintf('bytes=%d-%d', $offset, $offset + $length - 1),
            '@http' => self::HTTP,
        ])['Body']);
    }

    /**
     * Copies a checked file, inside R2, to where it is kept. Upload links do
     * not reach that place, so a published file cannot be swapped with an
     * old link. Fails if the file changed after it was described.
     */
    public function keep(string $from, string $to, string $etag, string $mimeType): void
    {
        $this->run(fn (S3Client $s3, string $bucket) => $s3->copyObject([
            'Bucket' => $bucket,
            'Key' => $to,
            'CopySource' => $bucket . '/' . $from,
            'CopySourceIfMatch' => $etag,
            'MetadataDirective' => 'REPLACE',
            'ContentType' => $mimeType,
            '@http' => ['timeout' => 60] + self::HTTP,
        ]));
    }

    /** Deleting a file that is not there is fine. */
    public function delete(string $key): void
    {
        $this->run(fn (S3Client $s3, string $bucket) => $s3->deleteObject(['Bucket' => $bucket, 'Key' => $key, '@http' => self::HTTP]));
    }

    /** Deletes when possible; when not, it is reported and the cleanup command tries again. */
    public function tryDelete(string $key): bool
    {
        try {
            $this->delete($key);

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    private function run(Closure $work): mixed
    {
        R2Config::ensureConfigured();
        $bucket = config('course_materials.bucket');
        if (! $bucket || $bucket === config('filesystems.disks.r2.bucket')) {
            throw new AppException(
                'R2_MATERIALS_BUCKET must name a private bucket of its own, not the public one of R2_BUCKET',
                500,
                'File Storage Not Set Up',
                'Course materials are not available yet. Please contact your school.'
            );
        }

        try {
            return $work(Storage::disk('r2')->getClient(), $bucket);
        } catch (Throwable $e) {
            throw new AppException(
                'Course material storage failed: ' . StorageError::describe($e),
                503,
                'File Storage Unavailable',
                'We could not reach the file storage. Please try again in a moment.',
                null,
                $e
            );
        }
    }
}
