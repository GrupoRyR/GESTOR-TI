<?php

namespace Tests\Feature\Corrections;

use App\Models\Correction;
use App\Models\TrackedApp;
use App\Support\Corrections\CorrectionImageStore;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The image of a correction at the storage level: the columns, what a file must be to be accepted, where it is kept
 * and when it is deleted. The routes and the audit are covered by CorrectionImageEndpointsTest.
 */
class CorrectionImageStoreTest extends TestCase
{
    use RefreshDatabase;

    /** A 1x1 lossless WebP, so the test needs no image library to make one. */
    private const WEBP = 'UklGRhoAAABXRUJQVlA4TA0AAAAvAAAAEAcQERGIiP4HAA==';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function store(): CorrectionImageStore
    {
        return app(CorrectionImageStore::class);
    }

    private function correction(): Correction
    {
        return Correction::factory()->for(TrackedApp::factory()->create(), 'app')->create();
    }

    private function png(string $name = 'captura.png'): UploadedFile
    {
        return UploadedFile::fake()->image($name, 40, 30);
    }

    // --- schema -------------------------------------------------------------------------------

    public function test_the_table_has_two_nullable_image_columns_and_a_row_has_no_image(): void
    {
        $this->assertTrue(Schema::hasColumns('app_corrections', ['image_path', 'image_mime']));

        $correction = $this->correction()->fresh();

        $this->assertNull($correction->image_path);
        $this->assertNull($correction->image_mime);
        $this->assertFalse($correction->hasImage());
    }

    public function test_running_the_migration_again_changes_nothing_and_going_back_drops_both_columns(): void
    {
        $migration = require database_path('migrations/2026_11_18_000001_add_image_to_app_corrections_table.php');
        $this->assertInstanceOf(Migration::class, $migration);
        Correction::factory()->for(TrackedApp::factory()->create(), 'app')->withImage()->create();

        $migration->up();

        $this->assertNotNull(DB::table('app_corrections')->value('image_path'));

        $migration->down();
        $this->assertFalse(Schema::hasColumn('app_corrections', 'image_path'));
        $this->assertFalse(Schema::hasColumn('app_corrections', 'image_mime'));

        $migration->up();
        $this->assertTrue(Schema::hasColumns('app_corrections', ['image_path', 'image_mime']));
    }

    public function test_the_image_columns_are_not_mass_assignable(): void
    {
        $correction = new Correction(['description' => 'Uno', 'image_path' => 'x.png', 'image_mime' => 'image/png']);

        $this->assertNull($correction->image_path);
        $this->assertNull($correction->image_mime);
    }

    public function test_the_factory_state_makes_a_correction_with_an_image(): void
    {
        $correction = Correction::factory()->for(TrackedApp::factory()->create(), 'app')->withImage()->create()->fresh();

        $this->assertTrue($correction->hasImage());
        $this->assertSame('image/png', $correction->image_mime);
        $this->assertStringStartsWith('corrections/', (string) $correction->image_path);
    }

    // --- what is accepted ----------------------------------------------------------------------

    /**
     * @return array<string, array{0: UploadedFile, 1: string}>
     */
    public static function accepted(): array
    {
        return [
            'png' => [UploadedFile::fake()->image('a.png', 20, 20), 'image/png'],
            'jpeg' => [UploadedFile::fake()->image('a.jpg', 20, 20), 'image/jpeg'],
            'webp' => [UploadedFile::fake()->createWithContent('a.webp', (string) base64_decode(self::WEBP)), 'image/webp'],
        ];
    }

    #[DataProvider('accepted')]
    public function test_a_png_jpeg_or_webp_picture_is_accepted(UploadedFile $file, string $mime): void
    {
        $this->assertNull($this->store()->problem($file));
        $this->assertSame($mime, $this->store()->put($file, 7)['mime']);
    }

    /**
     * @return array<string, array{0: UploadedFile, 1: string}>
     */
    public static function refused(): array
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';
        $gif = base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
        // A PNG header followed by padding past the 5 MB limit: the size is the only thing wrong with it.
        $big = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==').str_repeat("\0", CorrectionImageStore::MAX_BYTES);

        return [
            'svg with a png name' => [UploadedFile::fake()->createWithContent('a.png', $svg), 'El archivo no es una imagen PNG, JPEG o WebP.'],
            'svg with its own name' => [UploadedFile::fake()->createWithContent('a.svg', $svg), 'El archivo no es una imagen PNG, JPEG o WebP.'],
            'gif' => [UploadedFile::fake()->createWithContent('a.gif', (string) $gif), 'El archivo no es una imagen PNG, JPEG o WebP.'],
            'text with a png name' => [UploadedFile::fake()->createWithContent('a.png', 'esto no es una imagen'), 'El archivo no es una imagen PNG, JPEG o WebP.'],
            'a script with a jpg name' => [UploadedFile::fake()->createWithContent('a.jpg', '<?php echo 1;'), 'El archivo no es una imagen PNG, JPEG o WebP.'],
            'an empty file' => [UploadedFile::fake()->createWithContent('a.png', ''), 'El archivo no es una imagen PNG, JPEG o WebP.'],
            'more than 5 MB' => [UploadedFile::fake()->createWithContent('a.png', $big), 'La imagen no puede pesar más de 5 MB.'],
        ];
    }

    #[DataProvider('refused')]
    public function test_anything_else_is_refused_with_a_spanish_message_and_stores_nothing(UploadedFile $file, string $message): void
    {
        $this->assertSame($message, $this->store()->problem($file));

        try {
            $this->store()->put($file, 7);
            $this->fail('A refused file must not be stored.');
        } catch (InvalidArgumentException) {
            $this->assertSame([], Storage::disk('local')->allFiles());
        }
    }

    public function test_a_value_that_is_not_an_uploaded_file_is_refused(): void
    {
        $this->assertSame('El archivo no es válido. Elige otra imagen.', $this->store()->problem('imagen.png'));
        $this->assertSame('El archivo no es válido. Elige otra imagen.', $this->store()->problem(['a.png']));
    }

    public function test_a_failed_upload_is_refused(): void
    {
        $file = new UploadedFile($this->png()->getPathname(), 'a.png', 'image/png', UPLOAD_ERR_INI_SIZE, true);

        $this->assertSame('El archivo es demasiado grande para el servidor. Elige una imagen más pequeña.', $this->store()->problem($file));
    }

    // --- where it is kept ---------------------------------------------------------------------

    public function test_a_file_is_kept_on_the_private_disk_under_a_random_name_never_the_original(): void
    {
        $stored = $this->store()->put($this->png('Captura de pantalla 2026.png'), 7);

        $this->assertMatchesRegularExpression('#^corrections/7/[0-9a-f]{40}\.png$#', $stored['path']);
        $this->assertStringNotContainsString('Captura', $stored['path']);
        Storage::disk('local')->assertExists($stored['path']);
        $this->assertSame([$stored['path']], Storage::disk('local')->allFiles());
        $this->assertNotSame($stored['path'], $this->store()->put($this->png('Captura de pantalla 2026.png'), 7)['path']);
    }

    public function test_the_extension_comes_from_the_content_not_from_the_name(): void
    {
        // A real PNG that arrives named like a WebP.
        $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
        $stored = $this->store()->put(UploadedFile::fake()->createWithContent('engañosa.webp', $png), 7);

        $this->assertSame('image/png', $stored['mime']);
        $this->assertStringEndsWith('.png', $stored['path']);
    }

    public function test_the_private_disk_is_not_the_public_one(): void
    {
        $this->assertSame(storage_path('app/private'), config('filesystems.disks.local.root'));
        $this->assertNotSame(config('filesystems.disks.public.root'), config('filesystems.disks.local.root'));
        $this->assertSame('local', CorrectionImageStore::DISK);
    }

    // --- when it is deleted ---------------------------------------------------------------------

    public function test_a_file_is_deleted_only_after_the_transaction_commits(): void
    {
        $path = $this->store()->put($this->png(), 7)['path'];

        try {
            DB::transaction(function () use ($path): void {
                $this->store()->forgetAfterCommit($path);
                Storage::disk('local')->assertExists($path);
                throw new \RuntimeException('rolled back');
            });
        } catch (\RuntimeException) {
        }

        Storage::disk('local')->assertExists($path);

        DB::transaction(fn () => $this->store()->forgetAfterCommit($path));

        Storage::disk('local')->assertMissing($path);
    }

    public function test_attaching_replaces_the_file_and_removing_clears_the_columns(): void
    {
        $correction = $this->correction();

        $this->assertFalse($this->store()->attach($correction, $this->png()), 'the first image is an add, not a replace');
        $first = (string) $correction->fresh()->image_path;
        Storage::disk('local')->assertExists($first);

        $this->assertTrue($this->store()->attach($correction->fresh(), $this->png()), 'the second one replaces');
        $second = (string) $correction->fresh()->image_path;
        $this->assertNotSame($first, $second);
        Storage::disk('local')->assertMissing($first);
        Storage::disk('local')->assertExists($second);

        $this->store()->detach($correction->fresh());
        $this->assertFalse($correction->fresh()->hasImage());
        Storage::disk('local')->assertMissing($second);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_deleting_the_correction_deletes_its_file(): void
    {
        $correction = $this->correction();
        $this->store()->attach($correction, $this->png());
        $path = (string) $correction->fresh()->image_path;

        $correction->fresh()->delete();

        Storage::disk('local')->assertMissing($path);
    }

    public function test_no_file_is_left_when_the_save_fails(): void
    {
        $correction = $this->correction();
        Correction::saving(function (): void {
            throw new \RuntimeException('the database refused the change');
        });

        try {
            $this->store()->attach($correction, $this->png());
            $this->fail('The failure must reach the caller.');
        } catch (\RuntimeException) {
            $this->assertSame([], Storage::disk('local')->allFiles(), 'the new file is removed again');
        }
    }
}
