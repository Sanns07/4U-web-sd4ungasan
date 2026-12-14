<?php

namespace Database\Factories;

use App\Models\AcademicPeriod;
use App\Models\SchoolClass;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SchoolClass> */
class SchoolClassFactory extends Factory
{
    public function definition(): array
    {
        return [
            'academic_period_id' => AcademicPeriod::factory(),
            'name' => fake()->unique()->randomElement(['1A', '2A', '3A', '4A', '5A', '6A']),
            'grade_level' => fake()->numberBetween(1, 6),
            'room' => 'Ruang '.fake()->numberBetween(1, 20),
            'is_active' => true,
        ];
    }
}
