<?php

namespace Database\Factories;

use App\Models\Empresa;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Empresa> */
class EmpresaFactory extends Factory
{
    public function definition(): array
    {
        return [
            'ruc' => '20'.fake()->unique()->numerify('#########'),
            'razon_social' => mb_strtoupper(fake()->company()).' S.A.C.',
            'direccion' => fake()->streetAddress(),
            'ubigeo' => '150101',
            'tax_regime' => 'general',
            'entorno' => 'beta',
            'estado' => 'activa',
        ];
    }
}
