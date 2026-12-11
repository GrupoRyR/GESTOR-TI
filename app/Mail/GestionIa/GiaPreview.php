<?php

namespace App\Mail\GestionIa;

use App\Models\AppRequest;
use App\Models\Deployment;
use App\Models\DeploymentCheck;
use App\Models\ProjectRole;
use App\Models\TrackedApp;
use App\Support\GestionIa\BridgeHeartbeat;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Every Gestión IA notice rendered from invented data, for `mail:preview`. The models are made in memory and never
 * saved, so a preview works on an empty database and writes nothing. Nothing is read either: the request notices get
 * an invented question and version instead of reading them by the in-memory id. Invented texts and example.test only.
 */
final class GiaPreview
{
    /** @var list<string> */
    public const KINDS = [
        'gia-delivery-owner',
        'gia-delivery-area',
        'gia-delivery-ti',
        'gia-rollback',
        'gia-check-failed',
        'gia-request-'.AppRequest::STATUS_TO_APPROVE,
        'gia-request-'.AppRequest::STATUS_TO_AUTHORIZE,
        'gia-request-'.AppRequest::STATUS_QUESTIONS,
        'gia-request-'.AppRequest::STATUS_REJECTED,
        'gia-request-'.AppRequest::STATUS_DEPLOYED,
        'gia-request-'.AppRequest::STATUS_VERIFIED,
        'gia-reminder',
        'gia-escalation',
        'gia-owner-tasks',
        'gia-bridge-silent',
    ];

    /** The invented counts of the owner's weekly e-mail: easy (level 1) and total pending. */
    public const OWNER_EASY = 3;

    public const OWNER_PENDING = 7;

    /** The invented last call of the hub in the heartbeat preview (contract 1.5): never read from a token. */
    public const BRIDGE_LAST_CALL = '14/12/2026 10:00';

    /** The invented question and version the request previews show: a preview never reads a real request's thread. */
    public const QUESTION = '¿El filtro debe incluir las ciudades sin clientes activos?';

    public const VERSION = 'a1b2c3d';

    public static function html(string $kind, string $base): string
    {
        if ($kind === 'gia-owner-tasks') {
            return OwnerTasksEmail::build(self::OWNER_EASY, self::OWNER_PENDING, $base)->html;
        }

        if ($kind === 'gia-bridge-silent') {
            $lastCall = CarbonImmutable::createFromFormat('d/m/Y H:i', self::BRIDGE_LAST_CALL, GiaMail::TIMEZONE);

            return BridgeSilenceEmail::build($lastCall, BridgeHeartbeat::SILENT_MINUTES, $base)->html;
        }

        $now = CarbonImmutable::now();
        $app = (new TrackedApp)->forceFill(['code' => 'APP-00', 'name' => 'App de ejemplo']);
        $area = self::role(1, 'gerente-area', 'Gerente del área', true);
        $ti = self::role(2, GiaAudience::TI_ROLE_KEY, 'TI y seguridad');
        $checks = collect([
            self::check(1, $area, 'Abre el informe del mes y revisa el total.'),
            self::check(2, $area, 'Filtra por asesor y revisa que salgan sus clientes.'),
            self::check(3, $ti, 'Revisa que la sesión se cierre a los 30 minutos.'),
        ]);

        return match ($kind) {
            'gia-delivery-owner' => DeliveryEmail::build(self::deployment($now), $app, GiaAudience::OWNER, $checks, $base)->html,
            'gia-delivery-area' => DeliveryEmail::build(self::deployment($now), $app, GiaAudience::AREA, self::of($checks, $area), $base)->html,
            'gia-delivery-ti' => DeliveryEmail::build(self::deployment($now), $app, GiaAudience::TI, self::of($checks, $ti), $base)->html,
            'gia-rollback' => DeliveryEmail::build(self::deployment($now, Deployment::RESULT_ROLLED_BACK), $app, GiaAudience::OWNER, collect(), $base)->html,
            'gia-check-failed' => CheckFailedEmail::build(self::failed($checks->first(), $now), self::deployment($now), $app, $base)->html,
            'gia-reminder' => ReminderEmail::build(self::deployment($now->subHours(25)), $app, self::of($checks, $area), $base)->html,
            'gia-escalation' => EscalationEmail::build(self::deployment($now->subHours(49)), $app, $checks, $checks->mapWithKeys(fn (DeploymentCheck $check) => [$check->id => $now->subHours(49)])->all(), $now, $base)->html,
            default => str_starts_with($kind, 'gia-request-') && in_array($kind, self::KINDS, true)
                ? RequestEmail::build(self::request(substr($kind, strlen('gia-request-')), $area), $app, $base, self::QUESTION, self::VERSION)->html
                : throw new InvalidArgumentException('Unknown Gestión IA preview kind.'),
        };
    }

    private static function role(int $id, string $key, string $name, bool $approver = false): ProjectRole
    {
        return (new ProjectRole)->forceFill(['id' => $id, 'key' => $key, 'name' => $name, 'is_approver' => $approver]);
    }

    private static function check(int $id, ProjectRole $role, string $text): DeploymentCheck
    {
        $check = (new DeploymentCheck)->forceFill([
            'id' => $id,
            'deployment_id' => 101,
            'project_role_id' => $role->id,
            'role_key' => $role->key,
            'position' => $id,
            'text' => $text,
            'status' => DeploymentCheck::STATUS_PENDING,
        ]);

        return $check->setRelation('role', $role);
    }

    /**
     * @param  Collection<int, DeploymentCheck>  $checks
     * @return Collection<int, DeploymentCheck>
     */
    private static function of(Collection $checks, ProjectRole $role): Collection
    {
        return $checks->filter(fn (DeploymentCheck $check) => $check->project_role_id === $role->id)->values();
    }

    private static function deployment(CarbonImmutable $deployedAt, string $result = Deployment::RESULT_OK): Deployment
    {
        return (new Deployment)->forceFill([
            'id' => 101,
            'version' => self::VERSION,
            'previous_version' => '9f8e7d6',
            'result' => $result,
            'status' => $result === Deployment::RESULT_OK ? Deployment::STATUS_OPEN : Deployment::STATUS_CLOSED,
            'summary' => 'El informe del mes compara su total con SAP',
            'changes' => "El informe del mes muestra si su total coincide con SAP.\nEl filtro por asesor es más rápido.",
            'technical_report' => "148 pruebas en verde.\nSin cambios en la base de datos.",
            'qa_before' => ['tests' => 'ok', 'ci' => 'ok'],
            'qa_after' => ['smoke' => 'ok'],
            'deployed_at' => $deployedAt,
            'created_at' => $deployedAt,
        ]);
    }

    private static function failed(DeploymentCheck $check, CarbonImmutable $now): DeploymentCheck
    {
        return $check->forceFill([
            'status' => DeploymentCheck::STATUS_FAILED,
            'failure_reason' => "El total no coincide con SAP.\nFalta la última factura del mes.",
            'verified_at' => $now,
            'correction_id' => 7,
        ]);
    }

    private static function request(string $status, ProjectRole $role): AppRequest
    {
        $request = (new AppRequest)->forceFill([
            'id' => 55,
            'ref' => 'S-7K3M9Q2R4T',
            'kind' => AppRequest::KIND_REQUEST,
            'status' => $status,
            'title' => 'Filtro por ciudad en el informe',
            'need' => 'Poder ver el informe del mes solo de una ciudad.',
            'purpose' => 'Revisar la cartera de cada regional.',
            'check_text' => 'Filtra por Medellín y revisa que salgan solo sus clientes.',
            'risk_class' => 'datos_personales',
            'rejection_reason' => 'Ya existe un informe por regional en la app.',
            'deployment_id' => null,
        ]);

        return $request->setRelation('requesterRole', $role);
    }
}
