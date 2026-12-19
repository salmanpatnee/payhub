<?php

namespace App\Http\Requests\Central;

/**
 * Optional `from` and `to` for the summary; the rules live in `HasCentralRange`.
 */
class CentralSummaryRequest extends CentralApiRequest
{
    use HasCentralRange;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->rangeRules();
    }

    public function after(): array
    {
        return [$this->rangeCheck()];
    }
}
