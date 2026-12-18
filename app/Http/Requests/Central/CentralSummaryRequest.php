<?php

namespace App\Http\Requests\Central;

use App\Services\Central\CentralWindows;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Optional `from` and `to` (YYYY-MM-DD, days in CENTRAL_TIMEZONE) for the summary.
 * Both or neither. Any breach is the fixed `invalid_range` JSON.
 */
class CentralSummaryRequest extends CentralApiRequest
{
    private const MAX_DAYS = 366;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $day = ['string', 'regex:/^\d{4}-\d{2}-\d{2}$/', 'date_format:Y-m-d'];

        return [
            'from' => ['required_with:to', ...$day],
            'to' => ['required_with:from', ...$day],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty() || ! $this->has('from')) {
                return;
            }

            $timezone = (string) config('central.timezone');
            $from = CarbonImmutable::createFromFormat('!Y-m-d', $this->query('from'), $timezone);
            $to = CarbonImmutable::createFromFormat('!Y-m-d', $this->query('to'), $timezone);

            if ($from->gt($to) || $to->gt(CarbonImmutable::now($timezone)->startOfDay()) || $from->diffInDays($to) + 1 > self::MAX_DAYS) {
                $validator->errors()->add('from', 'invalid_range');
            }
        }];
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}|null
     */
    public function range(): ?array
    {
        if (! $this->has('from')) {
            return null;
        }

        return app(CentralWindows::class)->custom((string) $this->query('from'), (string) $this->query('to'));
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(response()->json(['error' => 'invalid_range'], 422));
    }
}
