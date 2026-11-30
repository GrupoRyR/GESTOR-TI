<?php

namespace Tests\Feature\Corrections;

use App\Enums\UserRole;
use App\Models\AuditEntry;
use App\Models\Correction;
use App\Models\TrackedApp;
use App\Support\Corrections\CorrectionImageStore;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Tracker\TrackerTestCase;

/**
 * The picture of a correction over HTTP: add it with the correction or later, replace it, remove it and see it.
 * Who may do what, what is stored and audited, what is refused and that a refused file leaves nothing behind.
 */
class CorrectionImageEndpointsTest extends TrackerTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function makeApp(string $code = 'APP-05'): TrackedApp
    {
        return TrackedApp::factory()->create(['code' => $code, 'name' => 'Gestor Cartera']);
    }

    private function correction(TrackedApp $app, bool $done = false): Correction
    {
        $factory = Correction::factory()->for($app, 'app');

        return ($done ? $factory->done() : $factory)->create(['description' => 'Cambiar el logo']);
    }

    /** A correction that already has a real file on the private disk, set up without events so it adds no audit rows. */
    private function withPicture(TrackedApp $app, bool $done = false): Correction
    {
        $correction = Correction::withoutEvents(fn () => $this->correction($app, $done));

        return $this->giveFile($correction);
    }

    /** Puts a real file on the private disk and records it in the columns, without events (so without audit rows). */
    private function giveFile(Correction $correction): Correction
    {
        $stored = app(CorrectionImageStore::class)->put($this->png(), (int) $correction->app_id);
        Correction::withoutEvents(fn () => $correction->forceFill(['image_path' => $stored['path'], 'image_mime' => $stored['mime']])->save());

        return $correction->fresh();
    }

    private function png(string $name = 'captura.png'): UploadedFile
    {
        return UploadedFile::fake()->image($name, 40, 30);
    }

    private function back(TrackedApp $app): string
    {
        return route('apps.show', $app).'#correcciones';
    }

    /** @return list<string> */
    private function files(): array
    {
        return Storage::disk('local')->allFiles();
    }

    private function attach(TrackedApp $app, Correction $correction, mixed $file = null): TestResponse
    {
        return $this->post(route('apps.corrections.image.store', [$app, $correction->id]), $file === null ? [] : ['image' => $file]);
    }

    private function lastEntry(TrackedApp $app): AuditEntry
    {
        return AuditEntry::query()->where('app_id', $app->id)->latest('id')->firstOrFail();
    }

    // --- add with the correction ------------------------------------------------------------------

    public function test_a_correction_is_added_with_its_picture_and_the_history_has_one_entry(): void
    {
        $admin = $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $before = AuditEntry::query()->count();

        $this->post(route('apps.corrections.store', $app), ['description' => 'Cambiar el logo', 'image' => $this->png()])
            ->assertRedirect($this->back($app))
            ->assertSessionHas('status', 'Corrección agregada.')
            ->assertSessionHasNoErrors();

        $correction = Correction::query()->sole();
        $this->assertTrue($correction->hasImage());
        $this->assertSame('image/png', $correction->image_mime);
        $this->assertSame([$correction->image_path], $this->files());
        $this->assertSame($before + 1, AuditEntry::query()->count(), 'one entry: the correction with its picture');
        $entry = $this->lastEntry($app);
        $this->assertSame('created', $entry->event);
        $this->assertSame($admin->id, $entry->user_id);
        $this->assertTrue($entry->new_values['image']);
    }

    public function test_a_correction_without_a_picture_is_still_added_as_before(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();

        $this->post(route('apps.corrections.store', $app), ['description' => 'Cambiar el logo'])->assertSessionHasNoErrors();

        $this->assertFalse(Correction::query()->sole()->hasImage());
        $this->assertFalse($this->lastEntry($app)->new_values['image']);
        $this->assertSame([], $this->files());
    }

    public function test_a_bad_picture_on_a_new_correction_stores_nothing_at_all(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();

        $this->post(route('apps.corrections.store', $app), [
            'description' => 'Cambiar el logo',
            'image' => UploadedFile::fake()->createWithContent('logo.png', 'no es una imagen'),
        ])->assertRedirect($this->back($app))->assertSessionHasErrors(['image' => CorrectionImageStore::MESSAGE_NOT_AN_IMAGE]);

        $this->assertSame(0, Correction::query()->count());
        $this->assertSame([], $this->files());
    }

    public function test_a_failed_save_removes_the_picture_that_was_written(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        Correction::saving(function (): void {
            throw new \RuntimeException('the database refused the change');
        });

        $this->withoutExceptionHandling();

        try {
            $this->post(route('apps.corrections.store', $app), ['description' => 'Cambiar el logo', 'image' => $this->png()]);
            $this->fail('The failure must reach the caller.');
        } catch (\RuntimeException) {
            $this->assertSame([], $this->files(), 'no orphan file');
            $this->assertSame(0, Correction::query()->count());
        }
    }

    // --- add, replace and remove later -----------------------------------------------------------------

    public function test_a_picture_is_added_to_an_existing_correction_and_audited_without_its_name(): void
    {
        $admin = $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $correction = $this->correction($app);

        $response = $this->attach($app, $correction, $this->png('Captura de pantalla 2026-11-18.png'))
            ->assertRedirect($this->back($app))
            ->assertSessionHas('status', 'Imagen agregada.')
            ->assertSessionHas('status_in', 'correcciones');

        $this->assertNull($response->getSession()->get('status_undo'), 'a file cannot be put back, so no Deshacer');
        $fresh = $correction->fresh();
        $this->assertTrue($fresh->hasImage());
        $this->assertMatchesRegularExpression('#^corrections/'.$app->id.'/[0-9a-f]{40}\.png$#', (string) $fresh->image_path);
        $this->assertSame([$fresh->image_path], $this->files());

        $entry = $this->lastEntry($app);
        $this->assertSame('image_added', $entry->event);
        $this->assertSame($admin->id, $entry->user_id);
        $this->assertFalse($entry->old_values['image']);
        $this->assertTrue($entry->new_values['image']);
        $this->assertStringNotContainsString('Captura', json_encode([$entry->old_values, $entry->new_values], JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('corrections/', json_encode([$entry->old_values, $entry->new_values], JSON_THROW_ON_ERROR));
    }

    public function test_a_new_picture_replaces_the_old_one_and_deletes_its_file(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $correction = $this->withPicture($app);
        $old = (string) $correction->image_path;

        $this->attach($app, $correction, $this->png())
            ->assertRedirect($this->back($app))
            ->assertSessionHas('status', 'Imagen cambiada.');

        $new = (string) $correction->fresh()->image_path;
        $this->assertNotSame($old, $new);
        $this->assertSame([$new], $this->files(), 'the old file is gone');
        $entry = $this->lastEntry($app);
        $this->assertSame('image_replaced', $entry->event);
        $this->assertTrue($entry->old_values['image']);
        $this->assertTrue($entry->new_values['image']);
    }

    public function test_removing_the_picture_clears_it_deletes_the_file_and_is_audited(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $correction = $this->withPicture($app);

        $response = $this->delete(route('apps.corrections.image.destroy', [$app, $correction->id]))
            ->assertRedirect($this->back($app))
            ->assertSessionHas('status', 'Imagen quitada.')
            ->assertSessionHas('status_in', 'correcciones');

        $this->assertNull($response->getSession()->get('status_undo'));
        $this->assertFalse($correction->fresh()->hasImage());
        $this->assertNull($correction->fresh()->image_mime);
        $this->assertSame([], $this->files());
        $entry = $this->lastEntry($app);
        $this->assertSame('image_removed', $entry->event);
        $this->assertTrue($entry->old_values['image']);
        $this->assertFalse($entry->new_values['image']);
    }

    public function test_removing_when_there_is_no_picture_changes_nothing_and_says_so(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $correction = $this->correction($app);
        $audit = AuditEntry::query()->count();

        $this->delete(route('apps.corrections.image.destroy', [$app, $correction->id]))
            ->assertRedirect($this->back($app))
            ->assertSessionHas('status', 'Esa corrección no tiene imagen.');

        $this->assertSame($audit, AuditEntry::query()->count());
    }

    public function test_deleting_the_correction_deletes_its_picture_too(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $correction = $this->withPicture($app);

        $this->delete(route('apps.corrections.destroy', [$app, $correction->id]))->assertRedirect($this->back($app));

        $this->assertSame(0, Correction::query()->count());
        $this->assertSame([], $this->files());
    }

    // --- what is refused ---------------------------------------------------------------------------

    /**
     * @return array<string, array{0: UploadedFile, 1: string}>
     */
    public static function badFiles(): array
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';
        $gif = (string) base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
        $big = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==').str_repeat("\0", CorrectionImageStore::MAX_BYTES);

        return [
            'svg' => [UploadedFile::fake()->createWithContent('a.svg', $svg), CorrectionImageStore::MESSAGE_NOT_AN_IMAGE],
            'svg named png' => [UploadedFile::fake()->createWithContent('a.png', $svg), CorrectionImageStore::MESSAGE_NOT_AN_IMAGE],
            'gif' => [UploadedFile::fake()->createWithContent('a.gif', $gif), CorrectionImageStore::MESSAGE_NOT_AN_IMAGE],
            'text named png' => [UploadedFile::fake()->createWithContent('a.png', 'esto no es una imagen'), CorrectionImageStore::MESSAGE_NOT_AN_IMAGE],
            'more than 5 MB' => [UploadedFile::fake()->createWithContent('a.png', $big), CorrectionImageStore::MESSAGE_TOO_BIG],
        ];
    }

    #[DataProvider('badFiles')]
    public function test_a_bad_file_is_refused_with_a_message_and_the_old_picture_stays(UploadedFile $file, string $message): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $correction = $this->withPicture($app);
        $before = $correction->fresh()->getAttributes();
        $files = $this->files();
        $audit = AuditEntry::query()->count();

        $this->attach($app, $correction, $file)
            ->assertRedirect($this->back($app))
            ->assertSessionHasErrors(['image' => $message]);

        $this->assertEquals($before, $correction->fresh()->getAttributes());
        $this->assertSame($files, $this->files());
        $this->assertSame($audit, AuditEntry::query()->count());
    }

    public function test_no_file_at_all_is_refused(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $correction = $this->correction($app);

        $this->attach($app, $correction)->assertSessionHasErrors(['image' => 'Elige una imagen para subir.']);
        $this->attach($app, $correction, 'imagen.png')->assertSessionHasErrors('image');

        $this->assertFalse($correction->fresh()->hasImage());
        $this->assertSame([], $this->files());
    }

    public function test_a_done_correction_keeps_its_picture_and_cannot_get_or_lose_one(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $with = $this->withPicture($app, done: true);
        $without = $this->correction($app, done: true);
        $files = $this->files();
        $audit = AuditEntry::query()->count();
        $message = 'Esa corrección ya está completada. Reábrela para cambiar su imagen.';

        $this->attach($app, $with, $this->png())->assertRedirect($this->back($app))->assertSessionHas('status', $message);
        $this->attach($app, $without, $this->png())->assertSessionHas('status', $message);
        $this->delete(route('apps.corrections.image.destroy', [$app, $with->id]))->assertSessionHas('status', $message);

        $this->assertTrue($with->fresh()->hasImage());
        $this->assertFalse($without->fresh()->hasImage());
        $this->assertSame($files, $this->files());
        $this->assertSame($audit, AuditEntry::query()->count());
    }

    // --- who may ---------------------------------------------------------------------------------

    /**
     * @return array<string, array{0: string}>
     */
    public static function writes(): array
    {
        return ['attach' => ['attach'], 'remove' => ['remove']];
    }

    private function write(string $action, TrackedApp $app, Correction $correction): TestResponse
    {
        return $action === 'attach'
            ? $this->attach($app, $correction, $this->png())
            : $this->delete(route('apps.corrections.image.destroy', [$app, $correction->id]));
    }

    #[DataProvider('writes')]
    public function test_admin_and_gerencia_may_write_on_any_app(string $action): void
    {
        foreach ([UserRole::Admin, UserRole::Gerencia] as $role) {
            $this->signInAs($role);
            $app = $this->makeApp('APP-'.random_int(100, 99999));

            $this->write($action, $app, $this->withPicture($app))->assertRedirect($this->back($app))->assertSessionHasNoErrors();
        }
    }

    #[DataProvider('writes')]
    public function test_an_owner_may_write_on_their_own_app_only(string $action): void
    {
        $owner = $this->signInAs(UserRole::Owner);
        $mine = TrackedApp::factory()->create(['code' => 'APP-01', 'owner_user_id' => $owner->id]);
        $other = $this->makeApp('APP-02');
        $theirs = $this->withPicture($other);
        $before = $theirs->fresh()->getAttributes();

        $this->write($action, $mine, $this->withPicture($mine))->assertRedirect($this->back($mine));
        $this->write($action, $other, $theirs)->assertForbidden();

        $this->assertEquals($before, $theirs->fresh()->getAttributes());
    }

    #[DataProvider('writes')]
    public function test_a_reader_gets_403_and_nothing_changes(string $action): void
    {
        $this->signInAs(UserRole::Reader);
        $app = $this->makeApp();
        $correction = $this->withPicture($app);
        $before = $correction->fresh()->getAttributes();
        $files = $this->files();
        $audit = AuditEntry::query()->count();

        $this->write($action, $app, $correction)->assertForbidden();

        $this->assertEquals($before, $correction->fresh()->getAttributes());
        $this->assertSame($files, $this->files());
        $this->assertSame($audit, AuditEntry::query()->count());
    }

    #[DataProvider('writes')]
    public function test_a_guest_is_sent_to_the_sign_in(string $action): void
    {
        $app = $this->makeApp();
        $correction = $this->withPicture($app);

        $this->write($action, $app, $correction)->assertRedirect('/login');

        $this->assertTrue($correction->fresh()->hasImage());
    }

    public function test_adding_a_picture_when_adding_a_correction_follows_the_same_rule(): void
    {
        $this->signInAs(UserRole::Reader);
        $app = $this->makeApp();

        $this->post(route('apps.corrections.store', $app), ['description' => 'Uno', 'image' => $this->png()])->assertForbidden();

        $this->assertSame([], $this->files());
    }

    #[DataProvider('writes')]
    public function test_an_unknown_correction_is_a_404_for_who_may_edit_and_a_403_for_who_may_not(string $action): void
    {
        $app = $this->makeApp();
        $ghost = new Correction;
        $ghost->id = 987654;

        $this->signInAs(UserRole::Admin);
        $this->write($action, $app, $ghost)->assertNotFound();

        $this->signInAs(UserRole::Reader);
        $this->write($action, $app, $ghost)->assertForbidden();

        $this->assertSame([], $this->files());
    }

    #[DataProvider('writes')]
    public function test_the_correction_of_another_app_is_a_404_and_is_not_touched(string $action): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp('APP-01');
        $theirs = $this->withPicture($this->makeApp('APP-02'));
        $before = $theirs->fresh()->getAttributes();
        $files = $this->files();

        $this->write($action, $app, $theirs)->assertNotFound();

        $this->assertEquals($before, $theirs->fresh()->getAttributes());
        $this->assertSame($files, $this->files());
    }

    // --- see it ------------------------------------------------------------------------------------

    /**
     * Every signed-in role may see a picture of an app it can open, its own or not.
     *
     * @return array<string, array{0: UserRole}>
     */
    public static function viewers(): array
    {
        return ['admin' => [UserRole::Admin], 'gerencia' => [UserRole::Gerencia], 'owner' => [UserRole::Owner], 'reader' => [UserRole::Reader]];
    }

    #[DataProvider('viewers')]
    public function test_the_picture_is_served_inline_with_its_own_type_to_every_signed_in_role(UserRole $role): void
    {
        $this->signInAs($role);
        $app = $this->makeApp();
        $correction = $this->withPicture($app);

        $response = $this->get(route('apps.corrections.image.show', [$app, $correction->id]))->assertOk();

        $this->assertSame('image/png', $response->headers->get('Content-Type'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertStringStartsWith('inline', (string) $response->headers->get('Content-Disposition'));
        $this->assertStringNotContainsString((string) $correction->image_path, (string) $response->headers->get('Content-Disposition'));
        $this->assertSame(Storage::disk('local')->get((string) $correction->image_path), $response->streamedContent());
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_a_done_correction_picture_is_served_too(): void
    {
        $this->signInAs(UserRole::Reader);
        $app = $this->makeApp();

        $this->get(route('apps.corrections.image.show', [$app, $this->withPicture($app, done: true)->id]))->assertOk();
    }

    public function test_a_guest_is_sent_to_the_sign_in_instead_of_seeing_the_picture(): void
    {
        $app = $this->makeApp();
        $correction = $this->withPicture($app);

        $this->get(route('apps.corrections.image.show', [$app, $correction->id]))->assertRedirect('/login');
    }

    public function test_the_picture_of_another_app_without_a_picture_or_with_its_file_gone_is_a_404(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp('APP-01');
        $theirs = $this->withPicture($this->makeApp('APP-02'));
        $plain = $this->correction($app);
        $lost = $this->withPicture($app);
        Storage::disk('local')->delete((string) $lost->image_path);

        $this->get(route('apps.corrections.image.show', [$app, $theirs->id]))->assertNotFound();
        $this->get(route('apps.corrections.image.show', [$app, $plain->id]))->assertNotFound();
        $this->get(route('apps.corrections.image.show', [$app, $lost->id]))->assertNotFound();
        $this->get(route('apps.corrections.image.show', [$app, 987654]))->assertNotFound();
    }

    public function test_a_stored_path_outside_the_pictures_folder_is_never_served(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        Storage::disk('local')->put('secreto.png', 'x');
        $correction = Correction::factory()->for($app, 'app')->create(['image_path' => '../secreto.png', 'image_mime' => 'image/png']);
        $other = Correction::factory()->for($app, 'app')->create(['image_path' => 'secreto.png', 'image_mime' => 'image/png']);

        $this->get(route('apps.corrections.image.show', [$app, $correction->id]))->assertNotFound();
        $this->get(route('apps.corrections.image.show', [$app, $other->id]))->assertNotFound();
    }

    public function test_pictures_live_on_the_private_disk_and_never_in_the_public_one(): void
    {
        Storage::fake('public');
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        $correction = $this->correction($app);

        $this->attach($app, $correction, $this->png())->assertSessionHasNoErrors();

        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertCount(1, Storage::disk('local')->allFiles());
        $this->assertStringNotContainsString('public', (string) $correction->fresh()->image_path);
        $this->assertSame(storage_path('app/private'), config('filesystems.disks.local.root'));
    }

    // --- the page --------------------------------------------------------------------------------------

    public function test_pictures_add_no_queries_to_the_app_page(): void
    {
        $this->signInAs(UserRole::Admin);
        $app = $this->makeApp();
        foreach (range(1, 3) as $i) {
            $this->correction($app);
        }
        $count = function () use ($app): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get(route('apps.show', $app))->assertOk();
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };
        $count(); // the first page of a session also loads the sign-in state, so it is not a fair baseline
        $plain = $count();

        foreach (Correction::query()->get() as $correction) {
            $this->giveFile($correction);
        }

        $this->assertSame($plain, $count());
    }
}
