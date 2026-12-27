<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory
 */
class LedgerDeletionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition()
    {
        return [
            'tenant_id' => tenant()?->id,
            'ledger_id' => $this->faker->unique()->numberBetween(1, 1000000),
            'ledger_define_id' => $this->faker->numberBetween(1, 1000),
            'deleted_reason' => 'define_cascade',
            'deleted_at' => now(),
            'completed_at' => now(),
            'ledger_snapshot' => null,
            'diffs_snapshot' => null,
        ];
    }

    /**
     * 中断した削除（completed_at が NULL）を作る。
     */
    public function incomplete()
    {
        return $this->state(fn (array $attributes) => [
            'completed_at' => null,
        ]);
    }

    /**
     * 個別削除（定義削除に伴わない）を作る。
     */
    public function manual()
    {
        return $this->state(fn (array $attributes) => [
            'deleted_reason' => 'manual',
        ]);
    }
}
