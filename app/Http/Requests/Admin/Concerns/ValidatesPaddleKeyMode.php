<?php

namespace App\Http\Requests\Admin\Concerns;

use Illuminate\Validation\Validator;

/**
 * A `pdl_sdbx_apikey_` key and a `test_` client token only go with `sandbox`, a `pdl_live_apikey_` key and a
 * `live_` client token only with `live` (spec 0019, AC-1). Other shapes are not judged here: Test connection
 * tells the admin if Paddle refuses the key.
 */
trait ValidatesPaddleKeyMode
{
    protected function typed(string $field): ?string
    {
        $value = $this->input($field);

        return is_string($value) && $value !== '' ? $value : null;
    }

    protected function checkKeyMode(Validator $validator, ?string $apiKey, ?string $clientToken): void
    {
        $environment = $this->input('environment');

        if (! is_string($environment)) {
            return;
        }

        if ($apiKey !== null) {
            if (str_starts_with($apiKey, 'pdl_sdbx_apikey_') && $environment !== 'sandbox') {
                $validator->errors()->add('api_key', 'This is a sandbox key. It only works with the sandbox environment.');
            }

            if (str_starts_with($apiKey, 'pdl_live_apikey_') && $environment !== 'live') {
                $validator->errors()->add('api_key', 'This is a live key. It only works with the live environment.');
            }
        }

        if ($clientToken !== null) {
            if (str_starts_with($clientToken, 'test_') && $environment !== 'sandbox') {
                $validator->errors()->add('client_token', 'This is a sandbox client token. It only works with the sandbox environment.');
            }

            if (str_starts_with($clientToken, 'live_') && $environment !== 'live') {
                $validator->errors()->add('client_token', 'This is a live client token. It only works with the live environment.');
            }
        }
    }
}
