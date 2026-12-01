<?php

namespace App\Services\AI;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Preserve legacy 1/7/30-day requests; explicit ranges contain at most 31 dates. */
final class ReportPeriodInput
{
    public static function filters(Request $request, bool $personal = false): array
    {
        $input = $request->validate([
            'start_date' => [$personal ? 'required' : 'sometimes', 'date_format:Y-m-d', 'before_or_equal:end_date'],
            'end_date' => ['required', 'date_format:Y-m-d'],
            'days' => ['required_without:start_date', 'integer', 'min:1', 'max:31'],
            'department_id' => $personal ? ['prohibited'] : ['nullable', 'integer', 'min:1'],
            'user_id' => ['prohibited'], 'employee_id' => ['prohibited'],
        ]);
        $days = isset($input['start_date'])
            ? (int) CarbonImmutable::parse($input['start_date'])->diffInDays(CarbonImmutable::parse($input['end_date'])) + 1
            : (int) $input['days'];
        if ($days < 1 || $days > 31 || (! isset($input['start_date']) && ! in_array($days, [1, 7, 30], true))
            || (isset($input['days']) && (int) $input['days'] !== $days)) {
            throw ValidationException::withMessages(['start_date' => 'Chọn khoảng từ 1 đến 31 ngày, khớp ngày bắt đầu và kết thúc.']);
        }

        return [$input['end_date'], $days, isset($input['department_id']) ? (int) $input['department_id'] : null];
    }
}
