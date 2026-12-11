<?php

namespace Tests\Feature\Branding;

use App\Enums\CompanyScope;
use App\Enums\UserRole;
use Tests\Feature\Tracker\TrackerTestCase;

/**
 * The app presents itself as "Implementación de Apps", with no group brand:
 * nothing the user reads may say "RYR" or call the two companies a "grupo".
 * (The `grupo` value of CompanyScope is stored data and a query-string value,
 * not text the user reads; only its label is.)
 */
class NoGroupBrandingTest extends TrackerTestCase
{
    public function test_the_app_name_default_has_no_group_brand(): void
    {
        $this->assertStringNotContainsString('RYR', file_get_contents(config_path('app.php')));
        $this->assertSame('Implementación de Apps', config('app.name'));
    }

    public function test_no_company_scope_label_says_grupo(): void
    {
        foreach (CompanyScope::cases() as $scope) {
            $this->assertDoesNotMatchRegularExpression('/grupo/i', $scope->label(), $scope->name);
        }
    }

    public function test_the_login_page_says_neither_ryr_nor_grupo(): void
    {
        $html = $this->get('/login')->assertOk()->getContent();

        $this->assertStringNotContainsString('RYR', $html);
        $this->assertDoesNotMatchRegularExpression('/\bgrupo\b/i', $html);
    }

    public function test_the_login_page_names_the_app_gestion_ti_next_to_its_mark(): void
    {
        $html = $this->get('/login')->assertOk()->getContent();

        $this->assertStringContainsString('<span aria-hidden="true" class="text-left text-sm leading-tight font-bold">Gestión TI</span>', $html);
        $this->assertStringNotContainsString('Implementación<br>de Apps', $html);
    }

    public function test_the_tracker_and_the_form_say_neither_ryr_nor_grupo(): void
    {
        $this->signInAs(UserRole::Admin);

        foreach ([route('home'), route('apps.create')] as $url) {
            $html = $this->get($url)->assertOk()->getContent();

            $this->assertStringNotContainsString('RYR', $html, $url);
            // Visible text only: `value="grupo"` on an option is data, not copy.
            $this->assertDoesNotMatchRegularExpression('/\bgrupo\b/i', strip_tags($html), $url);
        }
    }
}
