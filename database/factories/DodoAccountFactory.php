<?php

namespace Database\Factories;

use App\Models\DodoAccount;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DodoAccount>
 */
class DodoAccountFactory extends Factory
{
    public function definition(): array
    {
        return [
            'account_name' => $this->faker->company(),
            'prefix' => null,
            'api_key' => 'dodo_test_placeholder_for_dev_only',
            'webhook_secret' => null,
            'environment' => 'test_mode',
            'checkout_mode' => 'redirect',
            'product_id_usd' => 'pdt_'.$this->faker->regexify('[a-zA-Z0-9]{14}'),
            'product_id_gbp' => 'pdt_'.$this->faker->regexify('[a-zA-Z0-9]{14}'),
            'is_active' => true,
        ];
    }
}
