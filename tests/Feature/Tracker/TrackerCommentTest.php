<?php

namespace Tests\Feature\Tracker;

use App\Enums\UserRole;
use App\Http\Requests\StoreCommentRequest;
use App\Models\Comment;
use App\Models\TrackedApp;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;

class TrackerCommentTest extends TrackerTestCase
{
    private function makeApp(): TrackedApp
    {
        return TrackedApp::factory()->create(['code' => 'APP-05', 'name' => 'Gestor Cartera']);
    }

    /**
     * @return array<string, array{UserRole}>
     */
    public static function everyRole(): array
    {
        return TrackerAccessTest::everyRole();
    }

    // --- posting -----------------------------------------------------------

    #[DataProvider('everyRole')]
    public function test_every_role_can_comment(UserRole $role): void
    {
        $user = $this->signInAs($role);
        $app = $this->makeApp();

        $this->post(route('apps.comments.store', $app), ['body' => 'Primer comentario'])
            ->assertRedirect(route('apps.show', $app).'#comentarios');

        $comment = Comment::query()->sole();
        $this->assertSame($app->id, $comment->app_id);
        $this->assertSame($user->id, $comment->user_id);
        $this->assertSame('Primer comentario', $comment->body);
        $this->assertSame(Comment::KIND_COMMENT, $comment->kind);
        $this->assertNull($comment->source_message_id);
    }

    public function test_user_with_an_invalid_role_gets_403_and_nothing_is_stored(): void
    {
        $app = $this->makeApp();
        $user = User::factory()->create();
        $user->setRawAttributes(array_merge($user->getAttributes(), ['role' => 'nonsense']));
        $this->signIn($user);

        $this->post(route('apps.comments.store', $app), ['body' => 'Hola'])
            ->assertForbidden()
            ->assertSee('Acceso denegado');
        $this->assertSame(0, Comment::query()->count());
    }

    public function test_guest_is_redirected_and_nothing_is_stored(): void
    {
        $app = $this->makeApp();

        $this->post(route('apps.comments.store', $app), ['body' => 'Hola'])->assertRedirect('/login');
        $this->assertSame(0, Comment::query()->count());
    }

    public function test_unknown_app_code_is_404(): void
    {
        $this->signInAs();

        $this->post('/apps/NOPE/comments', ['body' => 'Hola'])->assertNotFound();
    }

    public function test_csrf_is_enforced(): void
    {
        $this->signInAs();
        $app = $this->makeApp();
        // Laravel skips CSRF checks in unit tests; switch them back on.
        $this->app->bind(PreventRequestForgery::class, fn ($app) => new class($app, $app->make('encrypter')) extends PreventRequestForgery
        {
            protected function runningUnitTests()
            {
                return false;
            }
        });

        $this->post(route('apps.comments.store', $app), ['body' => 'Hola'])->assertStatus(419);
        $this->assertSame(0, Comment::query()->count());
    }

    public function test_user_id_app_id_and_kind_cannot_be_set_from_the_request(): void
    {
        $actor = $this->signInAs();
        $victim = User::factory()->create();
        $app = $this->makeApp();
        $other = TrackedApp::factory()->create();

        $this->post(route('apps.comments.store', $app), [
            'body' => 'Mio',
            'user_id' => $victim->id,
            'app_id' => $other->id,
            'kind' => Comment::KIND_EMAIL,
            'source_message_id' => '<x@y>',
        ])->assertRedirect();

        $comment = Comment::query()->sole();
        $this->assertSame($actor->id, $comment->user_id);
        $this->assertSame($app->id, $comment->app_id);
        $this->assertSame(Comment::KIND_COMMENT, $comment->kind);
        $this->assertNull($comment->source_message_id);
    }

    public function test_body_is_trimmed_and_line_breaks_are_normalised(): void
    {
        $this->signInAs();
        $app = $this->makeApp();

        $this->post(route('apps.comments.store', $app), ['body' => "  uno\r\ndos  \r\n"])->assertRedirect();

        $this->assertSame("uno\ndos", Comment::query()->sole()->body);
    }

    public function test_success_flashes_a_status_message(): void
    {
        $this->signInAs();
        $app = $this->makeApp();

        $this->post(route('apps.comments.store', $app), ['body' => 'Hola']);

        $this->get(route('apps.show', $app))->assertSee('Comentario agregado');
    }

    public function test_html_in_a_comment_is_stored_as_text_and_shown_escaped(): void
    {
        $this->signInAs();
        $app = $this->makeApp();
        $evil = "<script>alert(1)</script>\n<b>negrita</b>";

        $this->post(route('apps.comments.store', $app), ['body' => $evil]);

        $this->assertSame($evil, Comment::query()->sole()->body);
        $html = $this->get(route('apps.show', $app))->getContent();
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringNotContainsString('<b>negrita</b>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('<br', $html);
    }

    // --- validation --------------------------------------------------------

    /**
     * @return array<string, array{mixed}>
     */
    public static function rejectedBodies(): array
    {
        return [
            'missing' => [null],
            'empty' => [''],
            'whitespace only' => ["  \r\n\t  "],
            'array' => [['x']],
            '5001 characters' => [str_repeat('a', 5001)],
            '5001 multibyte characters' => [str_repeat('ñ', 5001)],
        ];
    }

    #[DataProvider('rejectedBodies')]
    public function test_invalid_bodies_are_rejected_with_an_inline_error(mixed $body): void
    {
        $this->signInAs();
        $app = $this->makeApp();

        $this->post(route('apps.comments.store', $app), $body === null ? [] : ['body' => $body])
            ->assertRedirect(route('apps.show', $app).'#comentar')
            ->assertSessionHasErrors('body');

        $this->assertSame(0, Comment::query()->count());
    }

    public function test_exactly_5000_characters_are_accepted(): void
    {
        $this->signInAs();
        $app = $this->makeApp();

        $this->post(route('apps.comments.store', $app), ['body' => str_repeat('ñ', 5000)])->assertSessionHasNoErrors();

        $this->assertSame(5000, mb_strlen(Comment::query()->sole()->body));
    }

    public function test_errors_show_inline_and_the_typed_text_is_kept(): void
    {
        $this->signInAs();
        $app = $this->makeApp();
        $typed = str_repeat('x', 5001);

        $this->post(route('apps.comments.store', $app), ['body' => $typed]);
        $html = $this->get(route('apps.show', $app))->assertOk()->getContent();

        $this->assertStringContainsString('no puede superar 5000 caracteres', $html);
        $this->assertMatchesRegularExpression('/<textarea[^>]*aria-invalid="true"[^>]*>'.$typed.'<\/textarea>/', $html);
        $this->assertStringContainsString('role="alert"', $html);
    }

    public function test_empty_comment_error_is_in_spanish(): void
    {
        $this->signInAs();
        $app = $this->makeApp();

        $this->post(route('apps.comments.store', $app), ['body' => '   ']);

        $this->get(route('apps.show', $app))->assertSee('Escribe un comentario');
    }

    public function test_failed_validation_ignores_a_hostile_referer(): void
    {
        $this->signInAs();
        $app = $this->makeApp();

        $this->post(route('apps.comments.store', $app), ['body' => ''], ['Referer' => 'https://evil.test/'])
            ->assertRedirect(route('apps.show', $app).'#comentar');
    }

    // --- throttle ----------------------------------------------------------

    public function test_posting_is_limited_to_20_per_minute_per_user(): void
    {
        $this->signInAs();
        $app = $this->makeApp();

        for ($i = 1; $i <= 20; $i++) {
            $this->post(route('apps.comments.store', $app), ['body' => "c$i"])->assertRedirect();
        }
        $html = $this->post(route('apps.comments.store', $app), ['body' => 'c21'])->assertStatus(429)->getContent();

        $this->assertSame(20, Comment::query()->count());
        $this->assertStringContainsString('<html lang="es"', $html);
        $this->assertStringContainsString('Demasiadas solicitudes', $html);
        $this->assertStringNotContainsString('Too Many Requests', $html);
    }

    public function test_the_comment_limit_is_its_own_bucket_and_does_not_throttle_other_routes(): void
    {
        $this->signInAs();
        $app = $this->makeApp();

        for ($i = 1; $i <= 21; $i++) {
            $this->post(route('apps.comments.store', $app), ['body' => "c$i"]);
        }

        $this->assertNotSame(429, $this->get('/auth/microsoft/redirect')->getStatusCode());
        $this->get('/')->assertOk();
    }

    public function test_the_comment_limit_is_per_user(): void
    {
        $app = $this->makeApp();
        $this->signInAs();
        for ($i = 1; $i <= 21; $i++) {
            $this->post(route('apps.comments.store', $app), ['body' => "c$i"]);
        }

        $this->signInAs(UserRole::Reader, 'derivados');

        $this->post(route('apps.comments.store', $app), ['body' => 'otra persona'])
            ->assertRedirect(route('apps.show', $app).'#comentarios');
    }

    public function test_429_page_renders_without_a_user_or_a_session(): void
    {
        Route::get('/__throttled', fn () => abort(429));

        $html = $this->get('/__throttled')->assertStatus(429)->getContent();

        $this->assertStringContainsString('Demasiadas solicitudes', $html);
        $this->assertStringContainsString('data-brand="neutral"', $html);
    }

    // --- thread ------------------------------------------------------------

    /** @param  array<string, mixed>  $values */
    private function insertComment(TrackedApp $app, array $values): void
    {
        DB::table('comments')->insert(array_merge([
            'app_id' => $app->id, 'user_id' => null, 'kind' => Comment::KIND_COMMENT,
            'created_at' => '2027-01-01 00:00:00', 'updated_at' => '2027-01-01 00:00:00',
        ], $values));
    }

    public function test_thread_is_oldest_first_with_author_and_timestamp(): void
    {
        $this->signInAs();
        $app = $this->makeApp();
        $ana = User::factory()->create(['name' => 'Ana Torres']);
        $beto = User::factory()->create(['name' => 'Beto Ruiz']);

        // Inserted newest first on purpose. The app runs on America/Bogota, so the
        // stored wall time is already Bogota time and is shown unchanged.
        $this->insertComment($app, ['user_id' => $beto->id, 'body' => 'segundo', 'created_at' => '2027-01-02 15:30:00']);
        $this->insertComment($app, ['user_id' => $ana->id, 'body' => 'primero', 'created_at' => '2027-01-01 09:05:00']);

        $response = $this->get(route('apps.show', $app))->assertOk();

        $response->assertSeeInOrder(['Ana Torres', '01/01/2027 09:05', 'primero', 'Beto Ruiz', '02/01/2027 15:30', 'segundo']);
        $response->assertSee('datetime="2027-01-02T15:30:00-05:00"', false);
    }

    public function test_timestamps_are_converted_to_bogota_time_whatever_the_app_time_zone(): void
    {
        $this->signInAs();
        $app = $this->makeApp();
        $original = date_default_timezone_get();

        // An app running on UTC stores UTC wall time: 15:30 UTC is 10:30 in Bogota (UTC-5, no DST).
        config(['app.timezone' => 'UTC']);
        date_default_timezone_set('UTC');
        try {
            $this->insertComment($app, ['body' => 'en utc', 'created_at' => '2027-01-02 15:30:00']);

            $response = $this->get(route('apps.show', $app))->assertOk();
        } finally {
            date_default_timezone_set($original);
        }

        $response->assertSee('02/01/2027 10:30')->assertDontSee('02/01/2027 15:30');
        $response->assertSee('datetime="2027-01-02T10:30:00-05:00"', false);
    }

    public function test_overlap_notes_are_not_shown_on_the_detail_page(): void
    {
        $this->signInAs();
        $app = $this->makeApp();
        $app->markOverlap(TrackedApp::factory()->create(['code' => 'CLD-02']), 'NOTA-INTERNA-DEL-PIVOT');

        $this->get(route('apps.show', $app))->assertOk()->assertSee('CLD-02')->assertDontSee('NOTA-INTERNA-DEL-PIVOT');
    }

    // --- hostile input -------------------------------------------------------

    /**
     * @return array<string, array{mixed}>
     */
    public static function nonStringBodies(): array
    {
        return [
            'array' => [['x']],
            'nested array' => [['a' => ['b' => ['c']]]],
            'array with keys' => [['1' => 'x', '2' => 'y']],
        ];
    }

    #[DataProvider('nonStringBodies')]
    public function test_array_bodies_are_rejected_and_the_redirected_page_still_renders(mixed $body): void
    {
        $this->signInAs();
        $app = $this->makeApp();

        // No assertSessionHasErrors() here: it consumes the flashed errors the page must show.
        $this->post(route('apps.comments.store', $app), ['body' => $body])
            ->assertRedirect(route('apps.show', $app).'#comentar');

        // The flashed old input must not break the page it is redirected to.
        $this->get(route('apps.show', $app))->assertOk()->assertSee('Escribe un comentario');
        $this->assertSame(0, Comment::query()->count());
    }

    public function test_invalid_utf8_is_rejected_and_the_redirected_page_still_renders(): void
    {
        $this->signInAs();
        $app = $this->makeApp();

        $this->post(route('apps.comments.store', $app), ['body' => "texto \xFF\xFE roto"])
            ->assertRedirect(route('apps.show', $app).'#comentar');

        $this->get(route('apps.show', $app))->assertOk()->assertSee('role="alert"', false);
        $this->assertSame(0, Comment::query()->count());
    }

    public function test_invalid_utf8_gets_a_spanish_message_when_it_reaches_validation(): void
    {
        $request = new StoreCommentRequest;
        $validator = validator(['body' => "ok \xFF"], $request->rules(), $request->messages());

        $this->assertTrue($validator->fails());
        $this->assertSame('El comentario contiene caracteres no válidos.', $validator->errors()->first('body'));
    }

    public function test_comment_body_uses_pre_line_css_and_empty_thread_has_a_message(): void
    {
        $this->signInAs();
        $app = $this->makeApp();

        $this->get(route('apps.show', $app))->assertSee('Aún no hay comentarios');

        Comment::factory()->for($app, 'app')->create(['body' => "uno\ndos"]);
        $html = $this->get(route('apps.show', $app))->getContent();

        $this->assertStringContainsString("uno\ndos", $html);
        $this->assertMatchesRegularExpression('/class="t-prose[^"]*"[^>]*>\s*uno\ndos/', $html);
    }

    public function test_comment_without_a_user_is_labelled_and_email_comments_get_a_badge(): void
    {
        $this->signInAs();
        $app = $this->makeApp();
        Comment::factory()->for($app, 'app')->fromEmail()->create(['body' => 'respuesta por correo']);
        Comment::factory()->for($app, 'app')->create(['user_id' => null, 'body' => 'nota del sistema']);
        Comment::factory()->for($app, 'app')->create(['user_id' => User::factory()->create(['name' => 'Ana Torres']), 'body' => 'desde la web']);

        $html = $this->get(route('apps.show', $app))->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'Por correo'), 'only the email comment carries the badge');
        $this->assertStringContainsString('Sistema', $html);
        $this->assertStringContainsString('Ana Torres', $html);
    }

    public function test_threads_do_not_mix_between_apps(): void
    {
        $this->signInAs();
        $app = $this->makeApp();
        Comment::factory()->for(TrackedApp::factory()->create(), 'app')->create(['body' => 'de otra app']);

        $this->get(route('apps.show', $app))->assertDontSee('de otra app');
    }

    public function test_comment_form_is_labelled_and_posts_with_csrf(): void
    {
        $this->signInAs();
        $app = $this->makeApp();

        $html = $this->get(route('apps.show', $app))->assertOk()->getContent();

        $this->assertStringContainsString('action="'.route('apps.comments.store', $app).'"', $html);
        $this->assertStringContainsString('<label for="comentario"', $html);
        $this->assertMatchesRegularExpression('/<textarea id="comentario" name="body"[^>]*maxlength="5000"/', $html);
        $this->assertMatchesRegularExpression('/action="[^"]*comments"[^>]*>\s*<input type="hidden" name="_token"/', $html);
    }

    public function test_query_count_does_not_grow_with_the_number_of_comments(): void
    {
        $this->signInAs();
        $app = $this->makeApp();
        $url = route('apps.show', $app);
        $this->get($url)->assertOk(); // warm-up: the acting user caches its company

        $count = function () use ($url): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get($url)->assertOk();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };

        Comment::factory()->for($app, 'app')->count(3)->create();
        $few = $count();
        Comment::factory()->for($app, 'app')->count(15)->create();

        $this->assertSame($few, $count(), 'N+1 on comment authors');
    }
}
