<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\FakesViteManifest;
use Tests\Support\SignsInWithIdentity;
use Tests\TestCase;

class BrandFromCompanyTest extends TestCase
{
    use FakesViteManifest;
    use RefreshDatabase;
    use SignsInWithIdentity;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFakeViteManifest();
    }

    protected function tearDown(): void
    {
        $this->tearDownFakeViteManifest();
        parent::tearDown();
    }

    public function test_user_company_is_a_real_relation(): void
    {
        $company = Company::factory()->create(['slug' => 'segurex']);
        $user = User::factory()->create(['company_id' => $company->id]);

        $this->assertTrue($user->company->is($company));
    }

    public function test_user_whose_company_is_segurex_gets_the_segurex_brand(): void
    {
        $user = User::factory()->for(Company::factory()->create(['slug' => 'segurex']))->create();
        $this->signIn($user);

        $this->get('/')
            ->assertOk()
            ->assertSee('data-brand="segurex"', false);
    }

    public function test_user_whose_company_is_derivados_gets_the_derivados_brand(): void
    {
        $user = User::factory()->for(Company::factory()->create(['slug' => 'derivados']))->create();
        $this->signIn($user);

        $this->get('/')
            ->assertOk()
            ->assertSee('data-brand="derivados"', false);
    }

    public function test_user_without_a_company_stays_neutral(): void
    {
        $this->signIn(User::factory()->create());

        $this->get('/')
            ->assertOk()
            ->assertSee('data-brand="neutral"', false);
    }

    public function test_signed_in_user_sees_home(): void
    {
        $this->signIn(User::factory()->create());

        $this->get('/')->assertOk();
    }

    public function test_signed_in_home_has_unique_ids(): void
    {
        $this->signIn(User::factory()->create());

        preg_match_all('/\sid="([^"]+)"/', $this->get('/')->getContent(), $matches);

        $this->assertSame(array_unique($matches[1]), $matches[1], 'Duplicate ids in the page.');
    }
}
