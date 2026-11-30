<?php

namespace Tests\Feature\Mail;

use App\Models\AuditEntry;
use App\Models\NotificationRecipient;
use App\Models\OutboundEmail;
use App\Models\TrackedApp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class PreviewMailCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://tracker.example.test']);
        Queue::fake();
        NotificationRecipient::factory()->create(['email' => 'elena.ramos@segurex.com', 'kind' => 'new_app', 'active' => true]);
    }

    public function test_it_prints_the_html_of_the_app_with_that_code(): void
    {
        TrackedApp::factory()->create(['code' => 'APP-01', 'name' => 'Primera']);
        TrackedApp::factory()->create(['code' => 'APP-02', 'name' => 'Segunda']);
        OutboundEmail::query()->delete();

        $this->assertSame(0, Artisan::call('mail:preview', ['kind' => 'new-app', 'code' => 'APP-02']));

        $output = Artisan::output();
        $this->assertStringContainsString('<html lang="es"', $output);
        $this->assertStringContainsString('Segunda', $output);
        $this->assertStringNotContainsString('Primera', $output);
        $this->assertStringContainsString('https://tracker.example.test/apps/APP-02', $output);
    }

    public function test_without_a_code_it_uses_the_first_app_and_new_app_is_the_default_kind(): void
    {
        TrackedApp::factory()->create(['code' => 'APP-01', 'name' => 'Primera']);
        TrackedApp::factory()->create(['code' => 'APP-02', 'name' => 'Segunda']);

        $this->assertSame(0, Artisan::call('mail:preview'));

        $this->assertStringContainsString('Primera', Artisan::output());
    }

    public function test_it_is_read_only_and_sends_nothing(): void
    {
        TrackedApp::factory()->create(['code' => 'APP-01']);
        OutboundEmail::query()->delete();
        Queue::fake();
        Http::fake();
        $apps = TrackedApp::query()->count();
        $audit = AuditEntry::query()->count();

        Artisan::call('mail:preview', ['code' => 'APP-01']);

        $this->assertSame(0, OutboundEmail::query()->count());
        $this->assertSame($apps, TrackedApp::query()->count());
        $this->assertSame($audit, AuditEntry::query()->count());
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_the_html_is_printed_raw_without_the_console_formatter_touching_it(): void
    {
        TrackedApp::factory()->create(['code' => 'APP-01', 'name' => 'Ruta C:\\temp\\', 'description' => 'a <b>negrita</b> y <error>x</error>']);

        Artisan::call('mail:preview', ['code' => 'APP-01']);

        $output = Artisan::output();
        $this->assertStringContainsString('Ruta C:\\temp\\</td>', $output);
        $this->assertStringContainsString('&lt;error&gt;x&lt;/error&gt;', $output);
    }

    public function test_it_refuses_an_unknown_kind(): void
    {
        TrackedApp::factory()->create(['code' => 'APP-01']);

        $this->assertSame(1, Artisan::call('mail:preview', ['kind' => 'digest']));

        $this->assertStringContainsString('Unknown kind "digest"', Artisan::output());
        $this->assertStringNotContainsString('<html', Artisan::output());
    }

    public function test_it_refuses_an_unknown_code(): void
    {
        TrackedApp::factory()->create(['code' => 'APP-01']);

        $this->assertSame(1, Artisan::call('mail:preview', ['code' => 'APP-99']));

        $this->assertStringContainsString('No app with code "APP-99"', Artisan::output());
    }

    public function test_it_says_so_when_there_are_no_apps(): void
    {
        $this->assertSame(1, Artisan::call('mail:preview'));

        $this->assertStringContainsString('There are no apps to preview', Artisan::output());
    }
}
