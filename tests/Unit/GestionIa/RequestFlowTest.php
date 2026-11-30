<?php

namespace Tests\Unit\GestionIa;

use App\Support\GestionIa\RequestFlow;
use PHPUnit\Framework\TestCase;

/**
 * G3: the one server-side transition table of a request. Every (from, to, actor) triple is tried: exactly the triples
 * listed here are allowed, every other one is refused. The bridge never leaves `por_autorizar`, and only the owner does.
 */
class RequestFlowTest extends TestCase
{
    /** @var list<string> */
    private const ALLOWED = [
        'nueva>por_aprobar>requester',
        'nueva>en_estudio>approver',
        'por_aprobar>en_estudio>approver',
        'por_aprobar>rechazada>approver',
        'en_estudio>con_preguntas>bridge',
        'en_estudio>por_autorizar>bridge',
        'en_estudio>en_desarrollo>bridge',
        'en_estudio>rechazada>bridge',
        'con_preguntas>con_preguntas>bridge',
        'con_preguntas>en_estudio>requester',
        'con_preguntas>rechazada>bridge',
        'por_autorizar>en_desarrollo>owner',
        'por_autorizar>rechazada>owner',
        'en_desarrollo>con_preguntas>bridge',
        'en_desarrollo>desplegada>deployment',
        'en_desarrollo>rechazada>bridge',
        'desplegada>verificada>requester',
        'desplegada>en_desarrollo>requester',
    ];

    public function test_the_nine_states_and_the_five_actors_are_the_documented_ones(): void
    {
        $this->assertSame(
            ['nueva', 'por_aprobar', 'en_estudio', 'con_preguntas', 'por_autorizar', 'en_desarrollo', 'desplegada', 'verificada', 'rechazada'],
            RequestFlow::STATES,
        );
        $this->assertSame(['requester', 'approver', 'owner', 'bridge', 'deployment'], RequestFlow::ACTORS);
    }

    public function test_exactly_the_listed_transitions_are_allowed(): void
    {
        $allowed = [];
        $refused = 0;

        foreach (RequestFlow::STATES as $from) {
            foreach (RequestFlow::STATES as $to) {
                foreach (RequestFlow::ACTORS as $actor) {
                    if (RequestFlow::allows($from, $to, $actor)) {
                        $allowed[] = "{$from}>{$to}>{$actor}";
                    } else {
                        $refused++;
                    }
                }
            }
        }

        $this->assertEqualsCanonicalizing(self::ALLOWED, $allowed);
        $this->assertSame(9 * 9 * 5 - count(self::ALLOWED), $refused);
    }

    public function test_only_the_owner_takes_a_request_out_of_por_autorizar(): void
    {
        foreach (RequestFlow::STATES as $to) {
            foreach (['requester', 'approver', 'bridge', 'deployment'] as $actor) {
                $this->assertFalse(RequestFlow::allows('por_autorizar', $to, $actor), "{$actor} moved por_autorizar to {$to}");
            }
        }
    }

    public function test_verified_and_rejected_are_final(): void
    {
        foreach (['verificada', 'rechazada'] as $from) {
            foreach (RequestFlow::STATES as $to) {
                foreach (RequestFlow::ACTORS as $actor) {
                    $this->assertFalse(RequestFlow::allows($from, $to, $actor));
                }
            }
        }
    }

    public function test_unknown_states_and_actors_are_refused(): void
    {
        $this->assertFalse(RequestFlow::allows('en_estudio', 'aprobada', 'bridge'));
        $this->assertFalse(RequestFlow::allows('otra', 'en_estudio', 'approver'));
        $this->assertFalse(RequestFlow::allows('por_autorizar', 'en_desarrollo', 'admin'));
        $this->assertFalse(RequestFlow::allows('por_autorizar', 'en_desarrollo', ''));
    }
}
