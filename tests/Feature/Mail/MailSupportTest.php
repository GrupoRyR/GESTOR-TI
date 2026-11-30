<?php

namespace Tests\Feature\Mail;

use App\Mail\Support\ActorLabel;
use App\Mail\Support\DeliverableBaseUrl;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * The two small rules shared by the new-app e-mail and the digest.
 */
class MailSupportTest extends TestCase
{
    public function test_the_actor_label_is_the_name_or_a_generic_text(): void
    {
        $this->assertSame('Ana Pérez', ActorLabel::for('Ana Pérez'));
        $this->assertSame('Ana Pérez', ActorLabel::for("  Ana\r\nPérez "));
        $this->assertSame('Sistema', ActorLabel::for(null));
        $this->assertSame('Sistema', ActorLabel::for('   '));
        $this->assertSame('Una persona del equipo', ActorLabel::for('ana@segurex.com'));
        $this->assertSame('Una persona del equipo', ActorLabel::for('Ana <ana@segurex.com>'));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function badBases(): array
    {
        return [
            'empty' => [''],
            'localhost' => ['https://localhost'],
            'loopback' => ['https://127.0.0.1'],
            'v6' => ['https://[::1]'],
            'test tld' => ['https://tracker.test'],
            'http' => ['http://tracker.example.com'],
        ];
    }

    #[DataProvider('badBases')]
    public function test_in_production_a_bad_base_url_is_refused(string $base): void
    {
        $this->app['env'] = 'production';
        config(['app.url' => $base]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('APP_URL');

        DeliverableBaseUrl::assert();
    }

    public function test_in_production_a_public_https_base_is_returned_without_a_trailing_slash(): void
    {
        $this->app['env'] = 'production';
        config(['app.url' => 'https://apps.segurex.com/']);

        $this->assertSame('https://apps.segurex.com', DeliverableBaseUrl::assert());
    }

    public function test_outside_production_any_base_is_returned_as_it_is(): void
    {
        config(['app.url' => 'http://localhost:8000/']);

        $this->assertSame('http://localhost:8000', DeliverableBaseUrl::assert());
    }
}
