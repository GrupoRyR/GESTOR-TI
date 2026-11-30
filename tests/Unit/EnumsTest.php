<?php

namespace Tests\Unit;

use App\Enums\AppOrigin;
use App\Enums\AppStatus;
use App\Enums\CompanyScope;
use App\Enums\PriorityTier;
use App\Enums\UserRole;
use PHPUnit\Framework\TestCase;

class EnumsTest extends TestCase
{
    public function test_backing_values_are_the_stored_strings(): void
    {
        $this->assertSame(['sgx', 'sdc', 'grupo'], array_column(CompanyScope::cases(), 'value'));
        $this->assertSame(['ti', 'claude'], array_column(AppOrigin::cases(), 'value'));
        $this->assertSame(
            ['pendiente', 'en_desarrollo', 'en_pruebas', 'produccion'],
            array_column(AppStatus::cases(), 'value'),
        );
        $this->assertSame(['inmediato', 'corto', 'mediano'], array_column(PriorityTier::cases(), 'value'));
        $this->assertSame(['admin', 'gerencia', 'owner', 'reader'], array_column(UserRole::cases(), 'value'));
    }

    public function test_every_case_has_a_non_empty_spanish_label(): void
    {
        foreach ([CompanyScope::class, AppOrigin::class, AppStatus::class, PriorityTier::class, UserRole::class] as $enum) {
            foreach ($enum::cases() as $case) {
                $this->assertNotSame('', $case->label(), $enum.'::'.$case->name);
            }
        }
    }

    public function test_labels_match_the_original_inventory_wording(): void
    {
        $this->assertSame('Ejecutar inmediato', PriorityTier::Inmediato->label());
        $this->assertSame('Corto plazo', PriorityTier::Corto->label());
        $this->assertSame('Mediano plazo', PriorityTier::Mediano->label());
        $this->assertSame('Pendiente', AppStatus::Pendiente->label());
        $this->assertSame('En desarrollo', AppStatus::EnDesarrollo->label());
        $this->assertSame('En pruebas', AppStatus::EnPruebas->label());
        $this->assertSame('Producción', AppStatus::Produccion->label());
    }
}
