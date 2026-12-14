<?php

namespace Database\Factories;

use App\Models\PaddleAccount;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PaddleAccount>
 */
class PaddleAccountFactory extends Factory
{
    public function definition(): array
    {
        return [
            'account_name' => $this->faker->company(),
            'prefix' => null,
            'api_key' => 'pdl_sdbx_apikey_placeholder_for_dev_only',
            'webhook_secret' => null,
            'client_token' => 'test_'.$this->faker->regexify('[a-z0-9]{27}'),
            'environment' => 'sandbox',
            'product_id' => 'pro_'.$this->faker->regexify('[a-z0-9]{26}'),
            'is_active' => true,
        ];
    }
}
