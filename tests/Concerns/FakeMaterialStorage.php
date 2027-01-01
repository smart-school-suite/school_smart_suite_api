<?php

namespace Tests\Concerns;

use App\Exceptions\AppException;
use App\Services\CourseMaterial\MaterialStorage;
use App\Services\CourseMaterial\StoredObject;
use DateTimeInterface;

/** The bucket, in memory: what is in it, and what was asked of it. */
class FakeMaterialStorage extends MaterialStorage
{
    /** @var array<string, array{body: string, type: string}> */
    public array $objects = [];

    public bool $down = false;

    /** Runs right after a file was described, as a request arriving at that moment would. */
    public ?\Closure $afterDescribe = null;

    public function put(string $key, string $body, string $type): void
    {
        $this->objects[$key] = ['body' => $body, 'type' => $type];
    }

    public function uploadUrl(string $key, string $mimeType, int $size, DateTimeInterface $until): array
    {
        $this->check();

        return ['url' => "https://bucket.test/{$key}?until={$until->getTimestamp()}", 'headers' => ['Content-Type' => $mimeType]];
    }

    public function downloadUrl(string $key, string $filename, string $mimeType, DateTimeInterface $until): string
    {
        $this->check();

        return "https://bucket.test/{$key}?until={$until->getTimestamp()}&name=" . rawurlencode($filename);
    }

    public function describe(string $key): ?StoredObject
    {
        $this->check();
        $object = $this->objects[$key] ?? null;
        $found = $object ? new StoredObject(strlen($object['body']), $object['type'], md5($object['body'])) : null;
        if ($run = $this->afterDescribe) {
            $this->afterDescribe = null;
            $run();
        }

        return $found;
    }

    public function read(string $key, string $etag, int $offset, int $length): string
    {
        $this->check($key, $etag);

        return substr($this->objects[$key]['body'], $offset, $length);
    }

    public function keep(string $from, string $to, string $etag, string $mimeType): void
    {
        $this->check($from, $etag);
        $this->put($to, $this->objects[$from]['body'], $mimeType);
    }

    public function delete(string $key): void
    {
        $this->check();
        unset($this->objects[$key]);
    }

    private function check(?string $key = null, ?string $etag = null): void
    {
        if ($this->down || ($key && md5($this->objects[$key]['body'] ?? '') !== $etag)) {
            throw new AppException('Course material storage failed', 503, 'File Storage Unavailable', 'We could not reach the file storage. Please try again in a moment.');
        }
    }
}
