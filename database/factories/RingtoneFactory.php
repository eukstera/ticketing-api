<?php

namespace Database\Factories;

use App\Models\Ringtone;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Ringtone>
 */
class RingtoneFactory extends Factory
{
    protected $model = Ringtone::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->words(2, true),
            'original_name' => 'sound.wav',
            'path' => 'ringtones/'.Str::uuid().'.wav',
            'mime' => 'audio/wav',
            'size' => 1024,
            'department_id' => null,
            'uploaded_by' => fn () => User::factory()->departmentHead()->create()->id,
            'status' => true,
        ];
    }

    public function forDepartment(int $departmentId): static
    {
        return $this->state(['department_id' => $departmentId]);
    }

    public function inactive(): static
    {
        return $this->state(['status' => false]);
    }
}
