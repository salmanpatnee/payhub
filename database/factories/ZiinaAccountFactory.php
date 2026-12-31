<?php

namespace Database\Factories;

use App\Models\ZiinaAccount;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ZiinaAccount>
 */
class ZiinaAccountFactory extends Factory
{
    public function definition(): array
    {
        return [
            'account_name' => $this->faker->company(),
            'prefix' => null,
            'api_key' => 'ziina_placeholder_for_dev_only',
            'webhook_secret' => null,
            'is_test_mode' => true,
            'is_active' => true,
        ];
    }
}
