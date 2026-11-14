<?php

namespace Database\Factories;

use App\Models\QuittoInvoice;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<QuittoInvoice>
 */
class QuittoInvoiceFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'quitto_id' => fake()->unique()->numberBetween(1, 1_000_000),
            'user_id' => User::factory()->state(fn (): array => ['quitto_customer_id' => fake()->unique()->numberBetween(1, 1_000_000)]),
            'quitto_customer_id' => fn (array $attributes): int => (int) User::query()->whereKey($attributes['user_id'])->value('quitto_customer_id'),
            'number' => (string) fake()->unique()->numberBetween(1000, 9999),
            'title' => 'Website maintenance',
            'currency' => 'CHF',
            'total_cents' => 108100,
            'status' => QuittoInvoice::STATUS_SENT,
            'sent_at' => now()->subDays(5),
            'due_at' => now()->addDays(25),
            'remote_updated_at' => now()->subDays(5),
        ];
    }

    public function overdue(): static
    {
        return $this->state(fn (): array => ['sent_at' => now()->subDays(40), 'due_at' => now()->subDays(10)]);
    }

    public function paid(): static
    {
        return $this->state(fn (): array => ['status' => QuittoInvoice::STATUS_PAID, 'paid_at' => now()->subDay()]);
    }

    public function draft(): static
    {
        return $this->state(fn (): array => ['status' => QuittoInvoice::STATUS_CREATED, 'sent_at' => null, 'due_at' => null]);
    }
}
