<?php

namespace Database\Factories;

use App\Models\AppRequest;
use App\Models\TrackedApp;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AppRequest>
 */
class AppRequestFactory extends Factory
{
    protected $model = AppRequest::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'app_id' => TrackedApp::factory(),
            'ref' => AppRequest::newRef(),
            'kind' => AppRequest::KIND_REQUEST,
            'requester_name' => 'Andrés Pineda',
            'requester_tenant_id' => '11111111-1111-4111-8111-111111111111',
            'requester_object_id' => 'aaaaaaaa-0000-4000-8000-'.fake()->unique()->numerify('############'),
            'requester_role_key' => 'analista-cartera',
            'title' => 'Aviso cuando un cliente pasa a más de 90 días',
            'need' => 'Que la app me avise cuando un cliente de mi equipo pasa a más de 90 días.',
            'purpose' => 'Para llamar al cliente esa misma semana.',
            'status' => AppRequest::STATUS_TO_APPROVE,
        ];
    }

    public function status(string $status): static
    {
        return $this->state(fn () => ['status' => $status]);
    }
}
