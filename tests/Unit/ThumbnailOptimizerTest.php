<?php

namespace Tests\Unit;

use App\Services\ThumbnailOptimizer;
use Illuminate\Http\UploadedFile;
use PHPUnit\Framework\TestCase;

class ThumbnailOptimizerTest extends TestCase
{
    private array $tmpFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tmpFiles as $f) {
            @unlink($f);
        }
        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (!extension_loaded('gd')) {
            $this->markTestSkipped('GD extension not available.');
        }
    }

    /** Build an UploadedFile from raw image bytes. */
    private function upload(string $bytes, string $name): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'thumb') . '-' . $name;
        file_put_contents($path, $bytes);
        $this->tmpFiles[] = $path;

        return new UploadedFile($path, $name, null, null, true);
    }

    /** Random-ish picture: incompressible enough to give a heavy PNG (colour ints: no palette allocation, fast). */
    private function noisyImage(int $w, int $h)
    {
        $img = imagecreatetruecolor($w, $h);
        mt_srand(7);
        for ($i = 0; $i < 400; $i++) {
            imagefilledrectangle($img, mt_rand(0, $w), mt_rand(0, $h), mt_rand(0, $w), mt_rand(0, $h), mt_rand(0, 0xFFFFFF));
        }
        // pixel noise so the PNG really is big
        for ($y = 0; $y < $h; $y += 2) {
            for ($x = 0; $x < $w; $x += 2) {
                imagesetpixel($img, $x, $y, mt_rand(0, 0xFFFFFF));
            }
        }

        return $img;
    }

    private function png($img): string
    {
        ob_start();
        imagepng($img, null, 1);

        return (string) ob_get_clean();
    }

    private function jpeg($img, int $q = 90): string
    {
        ob_start();
        imagejpeg($img, null, $q);

        return (string) ob_get_clean();
    }

    private function dims(string $bytes): array
    {
        $i = getimagesizefromstring($bytes);

        return [$i[0], $i[1], $i['mime']];
    }

    public function test_large_portrait_png_is_shrunk_to_720x1280_jpeg(): void
    {
        $original = $this->png($this->noisyImage(1080, 1920));
        $result = (new ThumbnailOptimizer())->optimize($this->upload($original, 'cover.png'));

        $this->assertNotNull($result);
        $this->assertSame('jpg', $result['extension']);
        [$w, $h, $mime] = $this->dims($result['contents']);
        $this->assertSame([720, 1280, 'image/jpeg'], [$w, $h, $mime]);
        $this->assertLessThan(strlen($original), strlen($result['contents']));
    }

    public function test_landscape_cover_is_bounded_to_1280x720(): void
    {
        $original = $this->png($this->noisyImage(1920, 1080));
        $result = (new ThumbnailOptimizer())->optimize($this->upload($original, 'wide.png'));

        $this->assertNotNull($result);
        [$w, $h] = $this->dims($result['contents']);
        $this->assertSame([1280, 720], [$w, $h]);
    }

    public function test_small_and_light_image_is_left_untouched(): void
    {
        $img = imagecreatetruecolor(600, 900);
        imagefill($img, 0, 0, imagecolorallocate($img, 20, 90, 140));

        $this->assertNull((new ThumbnailOptimizer())->optimize($this->upload($this->png($img), 'flat.png')));
    }

    public function test_heavy_image_within_size_bounds_is_still_recompressed(): void
    {
        $original = $this->png($this->noisyImage(600, 900));
        $this->assertGreaterThan(ThumbnailOptimizer::KEEP_ORIGINAL_UNDER_BYTES, strlen($original));

        $result = (new ThumbnailOptimizer())->optimize($this->upload($original, 'heavy.png'));

        $this->assertNotNull($result);
        [$w, $h] = $this->dims($result['contents']);
        $this->assertSame([600, 900], [$w, $h]); // not upscaled / not downscaled, only re-encoded
        $this->assertLessThan(strlen($original), strlen($result['contents']));
    }

    public function test_transparent_png_is_flattened_onto_white(): void
    {
        $img = imagecreatetruecolor(1080, 1920);
        imagealphablending($img, false);
        imagesavealpha($img, true);
        imagefill($img, 0, 0, imagecolorallocatealpha($img, 0, 0, 0, 127)); // fully transparent
        $result = (new ThumbnailOptimizer())->optimize($this->upload($this->png($img), 'alpha.png'));

        $this->assertNotNull($result);
        $out = imagecreatefromstring($result['contents']);
        $rgb = imagecolorat($out, 10, 10);
        $this->assertGreaterThan(240, ($rgb >> 16) & 0xFF);
        $this->assertGreaterThan(240, ($rgb >> 8) & 0xFF);
        $this->assertGreaterThan(240, $rgb & 0xFF);
    }

    public function test_non_image_is_ignored(): void
    {
        $this->assertNull((new ThumbnailOptimizer())->optimize($this->upload('definitely not an image', 'x.jpg')));
    }

    public function test_bitmap_over_the_pixel_budget_is_not_decoded(): void
    {
        // 5000x5000 = 25 MP > MAX_SOURCE_PIXELS: only the header is read, the optimiser must bail out.
        $img = imagecreatetruecolor(5000, 5000);
        imagefill($img, 0, 0, imagecolorallocate($img, 1, 2, 3));

        $this->assertNull((new ThumbnailOptimizer())->optimize($this->upload($this->png($img), 'huge.png')));
    }

    /** Insert an EXIF APP1 segment with the given Orientation right after the JPEG SOI marker. */
    private function withExifOrientation(string $jpeg, int $orientation): string
    {
        $tiff = "II*\x00\x08\x00\x00\x00" . pack('v', 1) . pack('vvVV', 0x0112, 3, 1, $orientation) . pack('V', 0);
        $payload = "Exif\x00\x00" . $tiff;
        $segment = "\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload;

        return substr($jpeg, 0, 2) . $segment . substr($jpeg, 2);
    }

    public function test_exif_rotation_is_baked_into_the_pixels(): void
    {
        if (!function_exists('exif_read_data')) {
            $this->markTestSkipped('EXIF extension not available.');
        }

        // Landscape photo 1500x1000 with a red block in its TOP-LEFT corner, tagged "rotate 90 CW" (6).
        // Viewers show it as a 1000x1500 portrait with the red block in the TOP-RIGHT corner.
        $img = imagecreatetruecolor(1500, 1000);
        imagefill($img, 0, 0, imagecolorallocate($img, 255, 255, 255));
        imagefilledrectangle($img, 0, 0, 300, 300, imagecolorallocate($img, 255, 0, 0));
        $bytes = $this->withExifOrientation($this->jpeg($img), 6);

        $result = (new ThumbnailOptimizer())->optimize($this->upload($bytes, 'phone.jpg'));

        $this->assertNotNull($result);
        [$w, $h] = $this->dims($result['contents']);
        $this->assertGreaterThan($w, $h, 'result must be portrait after applying the EXIF rotation');
        $this->assertSame([720, 1080], [$w, $h]);

        $out = imagecreatefromstring($result['contents']);
        $topRight = imagecolorat($out, $w - 20, 20);
        $topLeft = imagecolorat($out, 20, 20);
        $this->assertGreaterThan(200, ($topRight >> 16) & 0xFF, 'red block should be top-right');
        $this->assertLessThan(80, ($topRight >> 8) & 0xFF);
        $this->assertGreaterThan(200, ($topLeft >> 8) & 0xFF, 'top-left should be white now');
    }

    public function test_mirrored_exif_orientation_keeps_the_original(): void
    {
        if (!function_exists('exif_read_data')) {
            $this->markTestSkipped('EXIF extension not available.');
        }

        $img = $this->noisyImage(1200, 800);
        $bytes = $this->withExifOrientation($this->jpeg($img, 95), 5); // transposed

        $this->assertNull((new ThumbnailOptimizer())->optimize($this->upload($bytes, 'mirrored.jpg')));
    }
}
