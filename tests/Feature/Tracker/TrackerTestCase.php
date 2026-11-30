<?php

namespace Tests\Feature\Tracker;

use App\Enums\UserRole;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\FakesViteManifest;
use Tests\Support\SignsInWithIdentity;
use Tests\TestCase;

/**
 * Shared helpers for the tracker page tests. Not a test itself (the name does
 * not end in "Test", so PHPUnit does not collect it).
 */
abstract class TrackerTestCase extends TestCase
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

    protected function signInAs(UserRole $role = UserRole::Reader, string $companySlug = 'segurex'): User
    {
        $company = Company::query()->where('slug', $companySlug)->first()
            ?? Company::factory()->create(['slug' => $companySlug]);
        $user = User::factory()->for($company)->create(['role' => $role]);
        $this->signIn($user, $company);

        return $user;
    }

    /**
     * App codes in the order they appear on the page (list or board).
     *
     * @return list<string>
     */
    protected function codesIn(TestResponse $response): array
    {
        preg_match_all('/data-app-code="([^"]*)"/', $response->getContent(), $matches);

        return $matches[1];
    }

    /**
     * Codes per board column, keyed by the status value of the column.
     *
     * @return array<string, list<string>>
     */
    protected function boardColumns(TestResponse $response): array
    {
        $parts = preg_split('/(?=data-column=")/', $response->getContent());
        array_shift($parts);

        $columns = [];
        foreach ($parts as $part) {
            preg_match('/^data-column="([^"]*)"/', $part, $column);
            // Cut at the next column's closing so cards of later markup never leak in.
            preg_match_all('/data-app-code="([^"]*)"/', $part, $codes);
            $columns[$column[1]] = $codes[1];
        }

        return $columns;
    }

    /** The text shown in a KPI tile, e.g. "46%" or "7". */
    protected function kpi(TestResponse $response, string $key): string
    {
        $this->assertSame(
            1,
            preg_match('/data-kpi="'.preg_quote($key, '/').'".*?class="t-kpi__value">\s*([^<\s]+)\s*</s', $response->getContent(), $match),
            "KPI tile [$key] not found.",
        );

        return $match[1];
    }
}
