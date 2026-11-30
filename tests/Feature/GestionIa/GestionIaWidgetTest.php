<?php

namespace Tests\Feature\GestionIa;

use Tests\TestCase;

/**
 * G2: widget.js and widget.css, the launcher host apps include (contract 1.1). Public files served without a session
 * (no cookie), with the configuration written in as JSON and nothing from the request. Invented hosts only.
 */
class GestionIaWidgetTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['gestion_ia.site' => 'example.test', 'app.url' => 'https://tracker.example.test']);
    }

    public function test_the_widget_script_is_public_has_its_config_and_sets_no_cookie(): void
    {
        $response = $this->get('/gestion-ia/widget.js')->assertOk();

        $this->assertStringStartsWith('text/javascript', (string) $response->headers->get('Content-Type'));
        $this->assertSame([], $response->headers->getCookies());
        $this->assertSame('cross-origin', $response->headers->get('Cross-Origin-Resource-Policy'));
        $body = $response->getContent();
        $this->assertStringNotContainsString('__GESTION_IA_CONFIG__', $body);
        $this->assertStringContainsString('"tracker":"https://tracker.example.test"', $body);
        $this->assertStringContainsString('"site":"example.test"', $body);
    }

    public function test_a_bad_site_setting_is_not_written_into_the_script(): void
    {
        config(['gestion_ia.site' => 'example.test"};alert(1);//']);

        $this->assertStringContainsString('"site":""', $this->get('/gestion-ia/widget.js')->getContent());
    }

    public function test_the_widget_stylesheet_is_public_and_sets_no_cookie(): void
    {
        $response = $this->get('/gestion-ia/widget.css')->assertOk();

        $this->assertStringStartsWith('text/css', (string) $response->headers->get('Content-Type'));
        $this->assertSame([], $response->headers->getCookies());
    }
}
