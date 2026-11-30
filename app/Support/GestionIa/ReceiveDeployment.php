<?php

namespace App\Support\GestionIa;

use App\Mail\GestionIa\DeliveryNotifier;
use App\Models\AppRequest;
use App\Models\Deployment;
use App\Models\DeploymentCheck;
use App\Models\ProjectRole;
use App\Models\TrackedApp;
use App\Support\Audit\AuditContext;
use App\Support\Audit\AuditRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Turns a deployment record into a delivery of one app (docs/gestion-ia-api.md), idempotently:
 *
 * - The record's `id` is unique inside the app. The same record sent again returns the existing delivery unchanged; a
 *   different record under the same id is a conflict. The comparison is the SHA-256 of the normalised record, so it
 *   does not depend on key order or on how the JSON was spaced.
 * - `ok`: one pending check per line, in order. A role key the app does not have yet becomes a role with a name derived
 *   from the key and no people, so an admin sees it on the roles screen. A good deployment with no checks is closed.
 * - `rolled_back`: nothing to verify; no checks and no roles are made and the delivery is closed.
 * - Everything runs in one transaction with the audit entries, under the actor «Gestión IA (<office>)», channel `api`.
 *   The office is the caller's word, so it names the actor only when it belongs to the token's app (see actorName());
 *   otherwise the actor is «Gestión IA (<app name>)». The delivery still stores the office as it was sent.
 *   Two simultaneous sends of one record are settled by the unique key: the loser reads and compares the winner.
 * - G4: a delivery made now queues its e-mails (DeliveryNotifier) inside the same transaction; a replay queues nothing.
 */
final class ReceiveDeployment
{
    public function __construct(private readonly DeliveryNotifier $notifier) {}

    /**
     * Who the audit says made the change: the record's office when it belongs to the token's app (it is the app code, or
     * one or more whole words of the app's name, compared as slugs: `cartera` and `gestor-de-cartera` for «Gestor de
     * Cartera»), else the app's own name. A token can only ever write to its own app, but the office is free text the
     * caller chooses, so it must not make an entry look as if another office did it.
     */
    public static function actorName(TrackedApp $app, string $office): string
    {
        $word = Str::slug($office);
        $name = Str::slug((string) $app->name);

        $belongs = $word !== '' && (
            $word === Str::slug((string) $app->code)
            || $word === $name
            || str_contains('-'.$name.'-', '-'.$word.'-')
        );

        return $belongs ? $office : (string) $app->name;
    }

    /**
     * @param  array<string, mixed>  $record  StoreDeploymentRequest::record()
     * @return array{0: Deployment, 1: bool} the delivery, and whether it was made now
     *
     * @throws DeploymentConflict when the id exists with another record
     * @throws TooManyRoles when the record would take the app over the role limit
     */
    public function handle(TrackedApp $app, array $record): array
    {
        $hash = self::fingerprint($record);

        $existing = $this->find($app, (string) $record['id']);
        if ($existing !== null) {
            return [$this->replay($existing, $hash), false];
        }

        $label = str_replace(':office', self::actorName($app, (string) $record['office']), (string) config('gestion_ia.actor_label'));

        $create = fn () => AuditContext::using(AuditContext::API, null, fn () => DB::transaction(fn () => $this->create($app, $record, $hash)), $label);

        try {
            return [$create(), true];
        } catch (UniqueConstraintViolationException) {
            // The same id arrived at the same moment: that delivery wins. Otherwise another delivery made one of the
            // same new roles first: the roles exist now, so one more try finds them.
            $winner = $this->find($app, (string) $record['id']);
            if ($winner !== null) {
                return [$this->replay($winner, $hash), false];
            }

            try {
                return [$create(), true];
            } catch (UniqueConstraintViolationException) {
                // A second collision: the same id won meanwhile (compare with it), or the race is still on (409, retry).
                $winner = $this->find($app, (string) $record['id']);
                if ($winner === null) {
                    throw new DeploymentConflict;
                }

                return [$this->replay($winner, $hash), false];
            }
        }
    }

    /** @param array<string, mixed> $record */
    public static function fingerprint(array $record): string
    {
        return hash('sha256', json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private function find(TrackedApp $app, string $id): ?Deployment
    {
        return Deployment::query()->where('app_id', $app->getKey())->where('external_id', $id)->first();
    }

    private function replay(Deployment $existing, string $hash): Deployment
    {
        if (! hash_equals((string) $existing->payload_hash, $hash)) {
            throw new DeploymentConflict;
        }

        return $existing;
    }

    /** @param array<string, mixed> $record */
    private function create(TrackedApp $app, array $record, string $hash): Deployment
    {
        $rolledBack = $record['result'] === Deployment::RESULT_ROLLED_BACK;
        $checks = $rolledBack ? [] : $record['checks'];
        $cited = $this->citedRequests($app, $record['requests'] ?? []);
        // G3: only a good deployment delivers requests, and only those in development; the rest stay as they are.
        $delivered = $rolledBack ? [] : array_values(array_filter($cited, fn (AppRequest $request) => $request->status === AppRequest::STATUS_DEVELOPMENT));
        $closed = $rolledBack || ($checks === [] && $delivered === []);

        $deployment = new Deployment;
        $deployment->forceFill([
            'app_id' => $app->getKey(),
            'external_id' => $record['id'],
            'office' => $record['office'],
            'version' => $record['version'],
            'previous_version' => $record['previous'],
            'prs' => $record['prs'],
            'url' => $record['url'],
            'result' => $record['result'],
            'summary' => $record['summary'],
            'qa_before' => $record['qa_before'],
            'qa_after' => $record['qa_after'],
            'audiences' => $record['audiences'],
            'changes' => $record['changes'],
            'technical_report' => $record['technical_report'],
            'payload_hash' => $hash,
            'deployed_at' => CarbonImmutable::parse((string) $record['date'])->setTimezone((string) config('app.timezone')),
            'status' => $closed ? Deployment::STATUS_CLOSED : Deployment::STATUS_OPEN,
            'closed_at' => $closed ? now() : null,
        ])->save();

        $roles = $this->roles($app, array_values(array_unique(array_column($checks, 'role'))));

        foreach ($checks as $index => $line) {
            $check = new DeploymentCheck;
            $check->forceFill([
                'deployment_id' => $deployment->getKey(),
                'project_role_id' => $roles[$line['role']]->getKey(),
                'role_key' => $line['role'],
                'position' => $index + 1,
                'text' => $line['text'],
                'status' => DeploymentCheck::STATUS_PENDING,
            ])->save();
        }

        foreach ($delivered as $index => $request) {
            $this->deliver($deployment, $request, count($checks) + $index + 1);
        }

        $this->notifier->notify($deployment);

        AuditRecorder::record($deployment, (int) $app->getKey(), 'created', [], [
            'external_id' => $deployment->external_id,
            'office' => $deployment->office,
            'version' => $deployment->version,
            'result' => $deployment->result,
            'summary' => $deployment->summary,
            'checks' => count($checks),
        ] + ($delivered === [] ? [] : ['requests' => count($delivered)]));

        return $deployment;
    }

    /**
     * The requests the record cites, locked, all of the token's app. A ref that is not a request of this app (unknown, or
     * of another app: the same answer) refuses the whole record.
     *
     * @param  list<string>  $refs
     * @return list<AppRequest>
     *
     * @throws ValidationException
     */
    private function citedRequests(TrackedApp $app, array $refs): array
    {
        if ($refs === []) {
            return [];
        }

        $found = AppRequest::query()->where('app_id', $app->getKey())->whereIn('ref', $refs)->lockForUpdate()->get()->keyBy('ref');
        $unknown = array_values(array_diff($refs, $found->keys()->all()));

        if ($unknown !== []) {
            throw ValidationException::withMessages(['requests' => array_map(fn (string $ref) => 'Unknown request ref: '.$ref, $unknown)]);
        }

        return array_values(array_map(fn (string $ref) => $found[$ref], $refs));
    }

    /** A request this deployment delivers: `desplegada`, linked, and a check for its requester only (PanelChecks). */
    private function deliver(Deployment $deployment, AppRequest $request, int $position): void
    {
        RequestFlow::move($request, AppRequest::STATUS_DEPLOYED, RequestFlow::DEPLOYMENT, [
            'deployment_id' => $deployment->getKey(),
        ], ['version' => $deployment->version]);

        $noun = $request->kind === AppRequest::KIND_IMPROVEMENT ? 'mejora' : 'solicitud';
        $check = new DeploymentCheck;
        $check->forceFill([
            'deployment_id' => $deployment->getKey(),
            'project_role_id' => $request->requester_role_id,
            'app_request_id' => $request->getKey(),
            'role_key' => $request->requester_role_key ?? 'solicitante',
            'position' => $position,
            'text' => Str::limit("Prueba tu {$noun}: «{$request->title}». ¿Quedó como la pediste?", DeploymentCheck::MAX_TEXT),
            'status' => DeploymentCheck::STATUS_PENDING,
        ])->save();
    }

    /**
     * The roles of the app for these keys, making the missing ones (audited by the model).
     *
     * @param  list<string>  $keys
     * @return array<string, ProjectRole>
     */
    private function roles(TrackedApp $app, array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        // The app row is locked so two deliveries cannot both pass the role limit.
        TrackedApp::query()->whereKey($app->getKey())->lockForUpdate()->first();
        $found = ProjectRole::query()->where('app_id', $app->getKey())->whereIn('key', $keys)->get()->keyBy('key')->all();
        $missing = array_values(array_diff($keys, array_keys($found)));

        if ($missing !== [] && ProjectRole::query()->where('app_id', $app->getKey())->count() + count($missing) > ProjectRole::MAX_PER_APP) {
            throw new TooManyRoles;
        }

        foreach ($missing as $key) {
            $role = new ProjectRole(['key' => $key, 'name' => ProjectRole::nameFromKey($key)]);
            $role->app_id = $app->getKey();
            $role->save();
            $found[$key] = $role;
        }

        return $found;
    }
}
