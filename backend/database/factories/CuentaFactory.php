<?php

namespace Database\Factories;

use App\Models\Cuenta;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Cuenta> */
class CuentaFactory extends Factory
{
    public function definition(): array
    {
        return [
            'nombre' => fake()->company(),
            'email' => fake()->unique()->companyEmail(),
            'estado' => 'activa',
        ];
    }
}
