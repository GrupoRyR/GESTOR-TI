<?php

namespace Tests\Feature\GestionIa;

use App\Models\GestionIaToken;
use App\Models\TrackedApp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * `php artisan gestion-ia:token`: makes a project token for one app, prints it once, stores only its hash, and revokes a
 * token of that app. Invented app codes only.
 */
class GestionIaTokenCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_prints_a_new_token_once_and_stores_only_its_hash(): void
    {
        $app = TrackedApp::factory()->create(['code' => 'APP-61']);

        $this->assertSame(0, Artisan::call('gestion-ia:token', ['app-code' => 'APP-61', '--name' => 'Coordinador cartera']));
        $output = Artisan::output();

        // Not `\b` at the end: a token may end in `-`, and then there is no word boundary before the line break.
        $this->assertMatchesRegularExpression('/\btrk_gia_[A-Za-z0-9_-]{64}(?![A-Za-z0-9_-])/', $output);
        preg_match('/\btrk_gia_[A-Za-z0-9_-]{64}(?![A-Za-z0-9_-])/', $output, $m);

        $token = GestionIaToken::query()->sole();
        $this->assertSame(GestionIaToken::SCOPE_PROJECT, $token->scope);
        $this->assertSame($app->id, (int) $token->app_id);
        $this->assertSame('Coordinador cartera', $token->name);
        $this->assertSame(hash('sha256', $m[0]), $token->token_hash);
        // The hash is not printed: the database keeps it, nobody needs to copy it.
        $this->assertStringNotContainsString($token->token_hash, $output);
    }

    public function test_the_name_defaults_and_an_unknown_app_fails(): void
    {
        TrackedApp::factory()->create(['code' => 'APP-61']);

        $this->assertSame(0, Artisan::call('gestion-ia:token', ['app-code' => 'app-61']));
        $this->assertSame('Coordinador', GestionIaToken::query()->sole()->name);

        $this->assertSame(1, Artisan::call('gestion-ia:token', ['app-code' => 'APP-99']));
        $this->assertSame(1, GestionIaToken::query()->count());
    }

    public function test_it_revokes_a_token_of_that_app_only(): void
    {
        $app = TrackedApp::factory()->create(['code' => 'APP-61']);
        $other = TrackedApp::factory()->create(['code' => 'APP-62']);
        [, $mine] = GestionIaToken::issueForApp($app, 'Uno');
        [, $theirs] = GestionIaToken::issueForApp($other, 'Otro');

        $this->assertSame(1, Artisan::call('gestion-ia:token', ['app-code' => 'APP-61', '--revoke' => (string) $theirs->id]));
        $this->assertNull($theirs->refresh()->revoked_at);

        $this->assertSame(0, Artisan::call('gestion-ia:token', ['app-code' => 'APP-61', '--revoke' => (string) $mine->id]));
        $this->assertNotNull($mine->refresh()->revoked_at);
        $this->assertDoesNotMatchRegularExpression('/trk_gia_/', Artisan::output());
        $this->assertSame(2, GestionIaToken::query()->count());
    }
}
