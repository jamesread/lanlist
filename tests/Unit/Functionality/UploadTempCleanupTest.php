<?php

declare(strict_types=1);

namespace Lanlist\Tests\Unit\Functionality;

use libAllure\ElementFile;
use PHPUnit\Framework\TestCase;

/** Banner uploads no longer leave their temporary copy in UPLOAD_TEMP_DIR. */
final class UploadTempCleanupTest extends TestCase
{
    private string $dir;

    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__, 3) . '/public/includes/functionality/organizer_images.php';
    }

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/lanlist-upload-test-' . getmypid();
        @mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        @rmdir($this->dir);
    }

    private function fileWithTemp(string $tempName): ElementFile
    {
        $file = new ElementFile('banner', 'Banner');
        $file->tempDir = $this->dir;
        (new \ReflectionProperty(ElementFile::class, 'tempName'))->setValue($file, $tempName);

        return $file;
    }

    public function testDeletesTheTempCopy(): void
    {
        $temp = tempnam($this->dir, 'up');
        lanlistDeleteUploadTempFile($this->fileWithTemp($temp));

        $this->assertFileDoesNotExist($temp);
    }

    public function testNeverDeletesOutsideTheTempDir(): void
    {
        $outside = tempnam(sys_get_temp_dir(), 'keep');
        lanlistDeleteUploadTempFile($this->fileWithTemp($outside));
        lanlistDeleteUploadTempFile($this->fileWithTemp($this->dir . '/../' . basename($outside)));

        $this->assertFileExists($outside);
        unlink($outside);
    }

    public function testNothingUploaded(): void
    {
        lanlistDeleteUploadTempFile(new ElementFile('banner', 'Banner'));
        $this->assertTrue(true);
    }
}
