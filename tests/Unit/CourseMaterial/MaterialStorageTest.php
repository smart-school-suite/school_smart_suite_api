<?php

namespace Tests\Unit\CourseMaterial;

use App\Exceptions\AppException;
use App\Services\CourseMaterial\MaterialStorage;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** The links and requests the real storage makes, without a network. */
class MaterialStorageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['filesystems.disks.r2' => [...config('filesystems.disks.r2'), 'key' => 'the-key', 'secret' => 'the-secret', 'bucket' => 'sss', 'endpoint' => 'https://account.r2.cloudflarestorage.com']]);
        config(['course_materials.bucket' => 'sss-materials']);
        Storage::forgetDisk('r2');
    }

    private function query(string $url): array
    {
        parse_str(parse_url($url, PHP_URL_QUERY), $query);

        return $query;
    }

    public function test_an_upload_link_is_for_one_file_of_one_type_and_size(): void
    {
        $target = app(MaterialStorage::class)->uploadUrl('course-material-uploads/a.pdf', 'application/pdf', 1234, now()->addMinutes(15));

        $this->assertSame('/sss-materials/course-material-uploads/a.pdf', parse_url($target['url'], PHP_URL_PATH));
        $this->assertSame(['Content-Type' => 'application/pdf'], $target['headers']);
        $query = $this->query($target['url']);
        $this->assertSame('content-length;content-type;host', $query['X-Amz-SignedHeaders']);
        $this->assertEqualsWithDelta(900, (int) $query['X-Amz-Expires'], 2);
        $this->assertStringNotContainsString('the-secret', $target['url']);

        $other = app(MaterialStorage::class)->uploadUrl('course-material-uploads/a.pdf', 'application/pdf', 1235, now()->addMinutes(15));
        $this->assertNotSame($query['X-Amz-Signature'], $this->query($other['url'])['X-Amz-Signature']);
    }

    public function test_a_download_link_names_the_file_and_expires(): void
    {
        $url = app(MaterialStorage::class)->downloadUrl('schools/b/x.pdf', 'Leçon "1".pdf', 'application/pdf', now()->addMinutes(5));

        $query = $this->query($url);
        $this->assertEqualsWithDelta(300, (int) $query['X-Amz-Expires'], 2);
        $this->assertSame("attachment; filename=\"Le__on _1_.pdf\"; filename*=UTF-8''Le%C3%A7on%20%221%22.pdf", $query['response-content-disposition']);
    }

    public function test_a_missing_file_is_not_an_error_but_a_refusal_is(): void
    {
        $handler = new MockHandler;
        $client = Storage::disk('r2')->getClient();
        $client->getHandlerList()->setHandler($handler);
        $fails = fn (int $status) => fn ($command) => new S3Exception('no', $command, ['response' => new Response($status)]);

        $handler->append(new Result(['ContentLength' => 9, 'ContentType' => 'Application/PDF; charset=x', 'ETag' => '"e"']), $fails(404), $fails(403));
        $storage = app(MaterialStorage::class);
        $found = $storage->describe('k');
        $this->assertSame([9, 'application/pdf', '"e"'], [$found->size, $found->mimeType, $found->etag]);
        $this->assertNull($storage->describe('k'));

        $this->expectException(AppException::class);
        $this->expectExceptionCode(503);
        $storage->describe('k');
    }

    public function test_the_public_bucket_of_pictures_is_never_used(): void
    {
        foreach ([null, '', 'sss'] as $bucket) {
            config(['course_materials.bucket' => $bucket]);
            try {
                app(MaterialStorage::class)->uploadUrl('k', 'application/pdf', 1, now()->addMinute());
                $this->fail('A link was signed without a private bucket.');
            } catch (AppException $e) {
                $this->assertSame(500, $e->getCode());
                $this->assertStringContainsString('R2_MATERIALS_BUCKET', $e->getMessage());
            }
        }
    }

    public function test_without_configuration_nothing_is_signed(): void
    {
        config(['filesystems.disks.r2.secret' => null]);
        try {
            app(MaterialStorage::class)->uploadUrl('k', 'application/pdf', 1, now()->addMinute());
            $this->fail('A link was signed without credentials.');
        } catch (AppException $e) {
            $this->assertSame(500, $e->getCode());
            $this->assertStringContainsString('R2_SECRET_ACCESS_KEY', $e->getMessage());
        }
    }
}
