<?php

namespace Tests\Feature\GestionIa;

use App\Models\AppRequest;
use App\Models\AuditEntry;
use App\Models\TrackedApp;
use App\Support\Audit\AuditContext;
use App\Support\Audit\AuditTimeline;
use App\Support\GestionIa\RequestFlow;
use App\Support\GestionIa\TransitionNotAllowed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * G3 data: the request tables, the public reference, and RequestFlow::move() on stored requests (the high-risk guard and
 * the history entry of every move). Invented data only.
 */
class GestionIaRequestDataTest extends TestCase
{
    use RefreshDatabase;

    private TrackedApp $cartera;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cartera = TrackedApp::factory()->create(['code' => 'APP-61', 'name' => 'Gestor de Cartera']);
    }

    private function request(string $status, array $extra = []): AppRequest
    {
        return AppRequest::factory()->for($this->cartera, 'app')->create(['status' => $status] + $extra);
    }

    public function test_the_tables_and_the_check_link_exist(): void
    {
        $this->assertTrue(Schema::hasTable('app_requests'));
        $this->assertTrue(Schema::hasTable('app_request_messages'));
        $this->assertTrue(Schema::hasColumn('deployment_checks', 'app_request_id'));
    }

    public function test_a_reference_is_random_and_has_the_public_shape(): void
    {
        $refs = array_map(fn () => AppRequest::newRef(), range(1, 200));

        foreach ($refs as $ref) {
            $this->assertMatchesRegularExpression(AppRequest::REF_PATTERN, $ref);
        }
        $this->assertCount(200, array_unique($refs));
    }

    public function test_the_bridge_cannot_send_an_unauthorized_high_risk_request_to_development(): void
    {
        $request = $this->request(AppRequest::STATUS_STUDY, ['risk' => AppRequest::RISK_HIGH, 'risk_class' => 'permisos']);

        $this->expectException(TransitionNotAllowed::class);
        RequestFlow::move($request, AppRequest::STATUS_DEVELOPMENT, RequestFlow::BRIDGE);
    }

    public function test_the_bridge_cannot_send_an_unclassified_request_to_development(): void
    {
        $request = $this->request(AppRequest::STATUS_STUDY);

        $this->assertNotNull(RequestFlow::refusal($request, AppRequest::STATUS_DEVELOPMENT, RequestFlow::BRIDGE));
    }

    public function test_the_bridge_sends_a_low_risk_or_authorized_request_to_development(): void
    {
        $low = $this->request(AppRequest::STATUS_STUDY, ['risk' => AppRequest::RISK_LOW, 'risk_class' => 'pantallas']);
        $authorized = $this->request(AppRequest::STATUS_STUDY, ['risk' => AppRequest::RISK_HIGH, 'risk_class' => 'permisos', 'authorized_at' => now()]);

        RequestFlow::move($low, AppRequest::STATUS_DEVELOPMENT, RequestFlow::BRIDGE);
        RequestFlow::move($authorized, AppRequest::STATUS_DEVELOPMENT, RequestFlow::BRIDGE);

        $this->assertSame(AppRequest::STATUS_DEVELOPMENT, $low->fresh()->status);
        $this->assertSame(AppRequest::STATUS_DEVELOPMENT, $authorized->fresh()->status);
    }

    public function test_a_refused_move_changes_nothing(): void
    {
        $request = $this->request(AppRequest::STATUS_TO_AUTHORIZE, ['risk' => AppRequest::RISK_HIGH, 'risk_class' => 'dinero']);

        try {
            RequestFlow::move($request, AppRequest::STATUS_DEVELOPMENT, RequestFlow::BRIDGE, ['risk' => AppRequest::RISK_LOW]);
            $this->fail('The bridge moved a request out of por_autorizar.');
        } catch (TransitionNotAllowed) {
        }

        $fresh = $request->fresh();
        $this->assertSame(AppRequest::STATUS_TO_AUTHORIZE, $fresh->status);
        $this->assertSame(AppRequest::RISK_HIGH, $fresh->risk);
        $this->assertSame(0, AuditEntry::query()->where('event', 'moved')->count());
    }

    public function test_every_move_is_written_to_the_history_with_its_actor(): void
    {
        $request = $this->request(AppRequest::STATUS_TO_APPROVE);

        AuditContext::using(AuditContext::API, null, fn () => RequestFlow::move($request, AppRequest::STATUS_STUDY, RequestFlow::APPROVER), 'Laura Méndez (Gestión IA)');

        $entry = AuditEntry::query()->where('auditable_type', $request->getMorphClass())->sole();
        $this->assertSame('moved', $entry->event);
        $this->assertSame('Laura Méndez (Gestión IA)', $entry->actor_label);
        $this->assertSame(['status' => AppRequest::STATUS_TO_APPROVE], $entry->old_values);
        $this->assertSame(AppRequest::STATUS_STUDY, $entry->new_values['status']);
        $this->assertSame($request->ref, $entry->new_values['ref']);
        $this->assertContains($request->getMorphClass(), AuditTimeline::gestionIaTypes());
    }
}
