<?php

declare(strict_types=1);

namespace Luster\Tests\Unit;

use Luster\Controllers\Public\AffiliateApplyController;
use Luster\Core\Application;
use Luster\Core\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * The affiliate application form's picture. A picture PHP turns away for its size
 * comes with no temporary file, and the form used to take that for "no picture
 * chosen", so the application went in without it and nobody was told. The upload
 * error is read first now.
 *
 * Only the answers that come before PHP's own upload checks are tested here; a
 * real upload can't be made from a test (is_uploaded_file()).
 */
final class AffiliateApplyImageUploadTest extends TestCase
{
    private string $root;
    private AffiliateApplyController $controller;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lstr_aff_apply_img_' . uniqid('', true);
        mkdir($this->root, 0777, true);
        file_put_contents($this->root . '/app.php', '<?php return ' . var_export(['app_url' => 'https://luster.test'], true) . ';');
        $this->controller = new AffiliateApplyController(new Application($this->root, $this->root . '/app.php'));
    }

    protected function tearDown(): void
    {
        unlink($this->root . '/app.php');
        rmdir($this->root);
    }

    /** @param array<string, mixed>|null $file */
    private function upload(?array $file): ?string
    {
        $request   = new Request([], [], ['REQUEST_METHOD' => 'POST'], $file === null ? [] : ['image' => $file], []);
        $imagePath = null;

        $result = (new ReflectionMethod(AffiliateApplyController::class, 'handleImageUpload'))
            ->invokeArgs($this->controller, [$request, &$imagePath]);

        self::assertNull($imagePath, 'nothing was saved');

        return $result;
    }

    public function testNoPictureChosenIsFine(): void
    {
        self::assertNull($this->upload(null));
        self::assertNull($this->upload(['name' => '', 'tmp_name' => '', 'error' => UPLOAD_ERR_NO_FILE, 'size' => 0]));
    }

    /** @return array<string, array{int}> */
    public static function tooBig(): array
    {
        return [
            'over the server limit' => [UPLOAD_ERR_INI_SIZE],
            'over the form limit'   => [UPLOAD_ERR_FORM_SIZE],
        ];
    }

    #[DataProvider('tooBig')]
    public function testAPictureTooBigToUploadIsReported(int $error): void
    {
        $result = $this->upload(['name' => 'big.png', 'tmp_name' => '', 'error' => $error, 'size' => 0]);

        self::assertSame('That image is too big to upload. Please choose a smaller one.', $result);
    }

    public function testAnyOtherUploadFailureIsReported(): void
    {
        $result = $this->upload(['name' => 'half.png', 'tmp_name' => '', 'error' => UPLOAD_ERR_PARTIAL, 'size' => 0]);

        self::assertSame('Image upload failed. Please try again.', $result);
    }
}
