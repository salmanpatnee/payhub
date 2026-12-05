<?php

namespace App\Http\Requests\Admin\Concerns;

use Illuminate\Validation\Validator;

/**
 * A `dodo_test_` key only goes with `test_mode`, a `dodo_live_` key only with `live_mode` (spec 0017, AC-1).
 * Other key shapes are not judged here: Test connection tells the admin if Dodo refuses the key.
 */
trait ValidatesDodoKeyMode
{
    /** The key to judge: the one typed now, else the stored one (Update with a blank key field). */
    protected function keyToCheck(): ?string
    {
        $typed = $this->input('api_key');

        return is_string($typed) && $typed !== '' ? $typed : null;
    }

    protected function checkKeyMode(Validator $validator, ?string $key): void
    {
        $environment = $this->input('environment');

        if ($key === null || ! is_string($environment)) {
            return;
        }

        if (str_starts_with($key, 'dodo_test_') && $environment !== 'test_mode') {
            $validator->errors()->add('api_key', 'This is a test key. It only works with test mode.');
        }

        if (str_starts_with($key, 'dodo_live_') && $environment !== 'live_mode') {
            $validator->errors()->add('api_key', 'This is a live key. It only works with live mode.');
        }
    }
}
