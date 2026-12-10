<?php

namespace App\Support;

use App\Models\Course;
use App\Models\Reconciliation;
use App\Models\Student;
use App\Models\StudentCourseDrop;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class BillingRenewal
{
    public static function monthSpan(string $payCycle): int
    {
        return match ($payCycle) {
            'monthly' => 1,
            'annual' => 12,
            default => 3,
        };
    }

    /**
     * 短期課 course_id（有設定開課起迄日）：一次性收費，不進續期／繳費名單。
     *
     * @return list<int>
     */
    public static function shortTermCourseIds(?array $onlyIds = null): array
    {
        $query = Course::query()
            ->where(function ($builder): void {
                $builder->whereNotNull('start_date')->orWhereNotNull('end_date');
            });

        if ($onlyIds !== null) {
            $ids = array_values(array_unique(array_map('intval', $onlyIds)));
            if ($ids === []) {
                return [];
            }
            $query->whereIn('id', $ids);
        }

        return $query->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * 排除短期課：一次性收費，不進續期／繳費名單。
     *
     * @param  list<int>  $courseIds
     * @return list<int>
     */
    public static function filterRenewableCourseIds(array $courseIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $courseIds)));
        if ($ids === []) {
            return [];
        }

        $shortIds = self::shortTermCourseIds($ids);
        if ($shortIds === []) {
            return $ids;
        }

        return array_values(array_filter(
            $ids,
            fn (int $id): bool => ! in_array($id, $shortIds, true)
        ));
    }

    public static function payCycleLabel(string $payCycle): string
    {
        return match ($payCycle) {
            'monthly' => '月繳',
            'annual' => '年繳',
            default => '季繳',
        };
    }

    public static function renewButtonLabel(string $payCycle): string
    {
        return match ($payCycle) {
            'monthly' => '產生下一月',
            'annual' => '產生下一年',
            default => '產生下一季',
        };
    }

    public static function nextStartDate(int $endYear, int $endMonth): string
    {
        return Carbon::create($endYear, $endMonth, 1)->addMonth()->startOfMonth()->toDateString();
    }

    /**
     * 該生是否已有任一帳期（含取消）。
     */
    public static function hasPriorPayments(Student $student): bool
    {
        return Reconciliation::query()
            ->where('student_id', $student->id)
            ->exists();
    }

    /**
     * 建議起算日：最後帳期月的下月 1 日；無帳期則 null。
     */
    public static function suggestedStartDate(Student $student): ?string
    {
        $latest = Reconciliation::query()
            ->where('student_id', $student->id)
            ->orderByDesc('billing_year')
            ->orderByDesc('billing_month')
            ->first(['billing_year', 'billing_month']);

        if ($latest === null) {
            return null;
        }

        return self::nextStartDate((int) $latest->billing_year, (int) $latest->billing_month);
    }

    /**
     * 最近一輪收款快照。
     *
     * @return array{
     *   end_year:int,
     *   end_month:int,
     *   pay_cycle:string,
     *   course_ids:list<int>
     * }|null
     */
    public static function lastBillingSnapshot(Student $student): ?array
    {
        $shortIds = self::shortTermCourseIds();

        $latestQuery = Reconciliation::query()
            ->where('student_id', $student->id)
            ->where('status', '!=', 'cancelled')
            ->whereNotNull('course_id');
        if ($shortIds !== []) {
            $latestQuery->whereNotIn('course_id', $shortIds);
        }
        $latest = $latestQuery
            ->orderByDesc('billing_year')
            ->orderByDesc('billing_month')
            ->first(['billing_year', 'billing_month', 'pay_cycle']);

        if ($latest === null) {
            return null;
        }

        $endYear = (int) $latest->billing_year;
        $endMonth = (int) $latest->billing_month;

        $payCycleQuery = Reconciliation::query()
            ->where('student_id', $student->id)
            ->where('billing_year', $endYear)
            ->where('billing_month', $endMonth)
            ->where('status', '!=', 'cancelled')
            ->whereNotNull('pay_cycle')
            ->where('pay_cycle', '!=', '');
        if ($shortIds !== []) {
            $payCycleQuery->whereNotIn('course_id', $shortIds);
        }
        $payCycle = $payCycleQuery->value('pay_cycle');

        $payCycle = is_string($payCycle) && in_array($payCycle, ['monthly', 'quarterly', 'annual'], true)
            ? $payCycle
            : 'quarterly';

        $span = self::monthSpan($payCycle);
        $end = Carbon::create($endYear, $endMonth, 1)->startOfMonth();
        $windowStart = $end->copy()->subMonths($span - 1);
        $startKey = ((int) $windowStart->year) * 12 + (int) $windowStart->month;
        $endKey = $endYear * 12 + $endMonth;

        $courseIdsQuery = Reconciliation::query()
            ->where('student_id', $student->id)
            ->where('status', '!=', 'cancelled')
            ->whereNotNull('course_id')
            ->whereRaw('(billing_year * 12 + billing_month) between ? and ?', [$startKey, $endKey]);
        if ($shortIds !== []) {
            $courseIdsQuery->whereNotIn('course_id', $shortIds);
        }
        $courseIds = $courseIdsQuery
            ->distinct()
            ->orderBy('course_id')
            ->pluck('course_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        if ($courseIds === []) {
            return null;
        }

        return [
            'end_year' => $endYear,
            'end_month' => $endMonth,
            'pay_cycle' => $payCycle,
            'course_ids' => $courseIds,
        ];
    }

    /**
     * 續期用：最近一輪「已繳」快照（與繳費名單一致），科目已排除停修與短期課。
     *
     * @return array{
     *   end_year:int,
     *   end_month:int,
     *   pay_cycle:string,
     *   course_ids:list<int>
     * }|null
     */
    public static function lastPaidRenewalSnapshot(Student $student): ?array
    {
        $shortIds = self::shortTermCourseIds();

        $latestQuery = Reconciliation::query()
            ->where('student_id', $student->id)
            ->where('status', 'paid')
            ->whereNotNull('course_id');
        if ($shortIds !== []) {
            $latestQuery->whereNotIn('course_id', $shortIds);
        }
        $latest = $latestQuery
            ->orderByDesc('billing_year')
            ->orderByDesc('billing_month')
            ->first(['billing_year', 'billing_month', 'pay_cycle']);

        if ($latest === null) {
            return null;
        }

        $endYear = (int) $latest->billing_year;
        $endMonth = (int) $latest->billing_month;

        $payCycleQuery = Reconciliation::query()
            ->where('student_id', $student->id)
            ->where('billing_year', $endYear)
            ->where('billing_month', $endMonth)
            ->where('status', 'paid')
            ->whereNotNull('pay_cycle')
            ->where('pay_cycle', '!=', '');
        if ($shortIds !== []) {
            $payCycleQuery->whereNotIn('course_id', $shortIds);
        }
        $payCycle = $payCycleQuery->value('pay_cycle');

        $payCycle = is_string($payCycle) && in_array($payCycle, ['monthly', 'quarterly', 'annual'], true)
            ? $payCycle
            : 'quarterly';

        $span = self::monthSpan($payCycle);
        $end = Carbon::create($endYear, $endMonth, 1)->startOfMonth();
        $windowStart = $end->copy()->subMonths($span - 1);
        $startKey = ((int) $windowStart->year) * 12 + (int) $windowStart->month;
        $endKey = $endYear * 12 + $endMonth;

        $courseIdsQuery = Reconciliation::query()
            ->where('student_id', $student->id)
            ->where('status', 'paid')
            ->whereNotNull('course_id')
            ->whereRaw('(billing_year * 12 + billing_month) between ? and ?', [$startKey, $endKey]);
        if ($shortIds !== []) {
            $courseIdsQuery->whereNotIn('course_id', $shortIds);
        }
        $courseIds = $courseIdsQuery
            ->distinct()
            ->orderBy('course_id')
            ->pluck('course_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        if ($courseIds === []) {
            return null;
        }

        if (Schema::hasTable('student_course_drops')) {
            $dropped = StudentCourseDrop::query()
                ->where('student_id', $student->id)
                ->whereIn('course_id', $courseIds)
                ->pluck('course_id')
                ->map(fn ($id) => (int) $id)
                ->all();
            $courseIds = array_values(array_filter(
                $courseIds,
                fn (int $id) => ! in_array($id, $dropped, true)
            ));
        }

        if ($courseIds === []) {
            return null;
        }

        return [
            'end_year' => $endYear,
            'end_month' => $endMonth,
            'pay_cycle' => $payCycle,
            'course_ids' => $courseIds,
        ];
    }

    /**
     * 明細頁續期按鈕用摘要。
     *
     * @return array{
     *   available:bool,
     *   button_label:string,
     *   start_date:string,
     *   pay_cycle:string,
     *   pay_cycle_label:string,
     *   course_count:int,
     *   span_months:int
     * }|null
     */
    public static function renewalSummary(Student $student): ?array
    {
        $snapshot = self::lastBillingSnapshot($student);
        if ($snapshot === null) {
            return null;
        }

        $startDate = self::nextStartDate($snapshot['end_year'], $snapshot['end_month']);

        return [
            'available' => true,
            'button_label' => self::renewButtonLabel($snapshot['pay_cycle']),
            'start_date' => $startDate,
            'pay_cycle' => $snapshot['pay_cycle'],
            'pay_cycle_label' => self::payCycleLabel($snapshot['pay_cycle']),
            'course_count' => count($snapshot['course_ids']),
            'span_months' => self::monthSpan($snapshot['pay_cycle']),
        ];
    }

    /**
     * 依科目上課日預選堂次（對齊前端 buildDefaultSessionEntries）。
     *
     * @param  list<int>  $courseIds
     * @return list<array{date:string, course_id:int}>
     */
    public static function defaultSessions(
        Student $student,
        array $courseIds,
        string $startDate,
        string $payCycle,
        ?int $spanOverride = null,
    ): array {
        $span = $spanOverride !== null && $spanOverride > 0 ? $spanOverride : self::monthSpan($payCycle);
        $start = Carbon::parse($startDate)->startOfDay();
        $end = Carbon::create($start->year, $start->month, 1)
            ->addMonths($span)
            ->subDay()
            ->startOfDay();

        $subjects = collect(EnrollmentPricing::subjectsForStudent($student))->keyBy('id');
        $out = [];
        $seen = [];

        foreach ($courseIds as $courseId) {
            $courseId = (int) $courseId;
            $subject = $subjects->get($courseId);
            if ($subject === null) {
                continue;
            }
            $weekdays = WeekdayDates::normalize($subject['weekdays'] ?? []);
            $rangeStart = $start->copy();
            $rangeEnd = $end->copy();
            $courseStart = isset($subject['start_date']) && is_string($subject['start_date']) && $subject['start_date'] !== ''
                ? Carbon::parse($subject['start_date'])->startOfDay()
                : null;
            $courseEnd = isset($subject['end_date']) && is_string($subject['end_date']) && $subject['end_date'] !== ''
                ? Carbon::parse($subject['end_date'])->startOfDay()
                : null;
            if ($courseStart !== null && $courseStart->gt($rangeStart)) {
                $rangeStart = $courseStart;
            }
            if ($courseEnd !== null && $courseEnd->lt($rangeEnd)) {
                $rangeEnd = $courseEnd;
            }
            if ($rangeStart->gt($rangeEnd)) {
                continue;
            }

            if ($weekdays !== []) {
                foreach (WeekdayDates::inRange($rangeStart, $rangeEnd, $weekdays) as $ymd) {
                    $key = $ymd.'#'.$courseId;
                    if (isset($seen[$key])) {
                        continue;
                    }
                    $seen[$key] = true;
                    $out[] = ['date' => $ymd, 'course_id' => $courseId];
                }
            }
        }

        usort(
            $out,
            fn (array $a, array $b): int => $a['date'] <=> $b['date'] ?: $a['course_id'] <=> $b['course_id']
        );

        return $out;
    }

    /**
     * 各科最後帳期月（year*12+month）。
     *
     * @param  list<int>  $courseIds
     * @return array<int, int>
     */
    public static function courseLastBillingKeys(Student $student, array $courseIds, bool $paidOnly = false): array
    {
        if ($courseIds === []) {
            return [];
        }

        return Reconciliation::query()
            ->where('student_id', $student->id)
            ->whereIn('course_id', $courseIds)
            ->when(
                $paidOnly,
                fn ($q) => $q->where('status', 'paid'),
                fn ($q) => $q->where('status', '!=', 'cancelled'),
            )
            ->groupBy('course_id')
            ->selectRaw('course_id, MAX(billing_year * 12 + billing_month) as last_key')
            ->pluck('last_key', 'course_id')
            ->mapWithKeys(fn ($key, $cid) => [(int) $cid => (int) $key])
            ->all();
    }

    public static function monthKeyLabel(int $key): string
    {
        return intdiv($key - 1, 12).'-'.((($key - 1) % 12) + 1);
    }

    /**
     * 各科下一期：從該科最後帳期月的下月起算一個繳別週期。
     * 沒有紀錄、或落後超過一期的科目，改用 $fallbackStart（學生整體下一期）。
     *
     * @param  list<int>  $courseIds
     * @return array{
     *   start_date:string,
     *   split:bool,
     *   course_months:array<int, list<string>>,
     *   months:list<array{y:int,m:int}>,
     *   sessions:list<array{date:string, course_id:int}>
     * }
     */
    public static function perCourseNextPeriod(
        Student $student,
        array $courseIds,
        string $fallbackStart,
        string $payCycle,
        bool $paidOnly = false,
    ): array {
        // 年繳：下一期＝方案／年繳優惠整段（一次收費），不可切成 7–9 這類期別切片
        if ($payCycle === 'annual') {
            $annualPlan = self::nextAnnualPeriodPlan($student, $courseIds, $fallbackStart);
            if ($annualPlan !== null) {
                return $annualPlan;
            }
        }

        $span = self::monthSpan($payCycle);
        $fallback = Carbon::parse($fallbackStart)->startOfDay();
        $fallbackKey = (int) $fallback->year * 12 + (int) $fallback->month;
        $lastKeys = self::courseLastBillingKeys($student, $courseIds, $paidOnly);
        $subjectsById = collect(EnrollmentPricing::subjectsForStudent($student))->keyBy('id');
        $anyCustom = false;

        $courseMonths = [];
        $sessions = [];
        $startKeys = [];
        $startDates = [];
        foreach ($courseIds as $courseId) {
            $courseId = (int) $courseId;
            $last = $lastKeys[$courseId] ?? null;
            $startKey = $last !== null && $last + 1 < $fallbackKey && $last + 1 >= $fallbackKey - $span
                ? $last + 1
                : $fallbackKey;

            $subject = $subjectsById->get($courseId);
            $isCustom = is_array($subject) && ($subject['unit'] ?? 'month') === 'custom_period';

            if ($isCustom) {
                $anyCustom = true;
                $periods = is_array($subject['periods'] ?? null) ? $subject['periods'] : [];
                $labels = CustomBillingPeriod::remainingMonthLabels($periods, $startKey);
                if ($labels === []) {
                    // 不在任何期別內（期別未涵蓋該月）：往後找最近的期別起始
                    for ($probe = $startKey; $probe < $startKey + 12; $probe++) {
                        $candidate = CustomBillingPeriod::remainingMonthLabels($periods, $probe);
                        if ($candidate !== []) {
                            $labels = $candidate;
                            $startKey = $probe;
                            break;
                        }
                    }
                }
                if ($labels === []) {
                    $labels = [self::monthKeyLabel($startKey)];
                }
                $courseMonths[$courseId] = $labels;
                [$sy, $sm] = array_map('intval', explode('-', $labels[0]));
                $startDate = Carbon::create($sy, $sm, 1)->toDateString();
                $startKeys[$courseId] = $sy * 12 + $sm;
                $startDates[] = $startDate;
                foreach (self::defaultSessions($student, [$courseId], $startDate, $payCycle, count($labels)) as $session) {
                    $sessions[] = $session;
                }

                continue;
            }

            $startDate = $startKey === $fallbackKey
                ? $fallback->toDateString()
                : Carbon::create(intdiv($startKey - 1, 12), (($startKey - 1) % 12) + 1, 1)->toDateString();

            $startKeys[$courseId] = $startKey;
            $startDates[] = $startDate;
            for ($i = 0; $i < $span; $i++) {
                $courseMonths[$courseId][] = self::monthKeyLabel($startKey + $i);
            }
            foreach (self::defaultSessions($student, [$courseId], $startDate, $payCycle) as $session) {
                $sessions[] = $session;
            }
        }

        usort(
            $sessions,
            fn (array $a, array $b): int => $a['date'] <=> $b['date'] ?: $a['course_id'] <=> $b['course_id']
        );

        $monthKeys = [];
        foreach ($courseMonths as $keys) {
            foreach ($keys as $label) {
                [$y, $m] = array_map('intval', explode('-', $label));
                $monthKeys[$y * 12 + $m] = ['y' => $y, 'm' => $m];
            }
        }
        ksort($monthKeys);
        sort($startDates);

        $monthSets = array_map(fn (array $labels): string => implode(',', $labels), $courseMonths);

        return [
            'start_date' => $startDates[0] ?? $fallback->toDateString(),
            'split' => $anyCustom || count(array_unique($startKeys)) > 1 || count(array_unique($monthSets)) > 1,
            'course_months' => $courseMonths,
            'months' => array_values($monthKeys),
            'sessions' => $sessions,
        ];
    }

    /**
     * 年繳下一期：對齊年繳方案（或期別「開放年繳」）的完整起迄月。
     *
     * @param  list<int>  $courseIds
     * @return array{
     *   start_date:string,
     *   split:bool,
     *   course_months:array<int, list<string>>,
     *   months:list<array{y:int,m:int}>,
     *   sessions:list<array{date:string, course_id:int}>
     * }|null
     */
    public static function nextAnnualPeriodPlan(
        Student $student,
        array $courseIds,
        string $fallbackStart,
    ): ?array {
        $courseIds = array_values(array_unique(array_map('intval', $courseIds)));
        sort($courseIds);
        if ($courseIds === []) {
            return null;
        }

        $fallback = Carbon::parse($fallbackStart)->startOfMonth();
        $fallbackKey = (int) $fallback->year * 12 + (int) $fallback->month;

        $startMonth = null;
        $endMonth = null;
        $endNextYear = false;

        foreach (Grade9AnnualPackage::packagesForStudent($student) as $pack) {
            if (! ($pack['ready'] ?? false)) {
                continue;
            }
            $required = array_values(array_map('intval', $pack['required_course_ids'] ?? []));
            sort($required);
            if ($required !== $courseIds) {
                continue;
            }
            $startMonth = (int) ($pack['start_month'] ?? 0);
            $endMonth = (int) ($pack['end_month'] ?? 0);
            $endNextYear = ! empty($pack['end_next_year']);
            break;
        }

        if ($startMonth === null || $startMonth < 1 || $startMonth > 12 || $endMonth < 1 || $endMonth > 12) {
            // 無剛好符合的年繳方案時，改用科目「開放年繳」起迄
            $subjects = collect(EnrollmentPricing::subjectsForStudent($student))->keyBy('id');
            foreach ($courseIds as $courseId) {
                $subject = $subjects->get($courseId);
                if (! is_array($subject) || empty($subject['allow_annual'])) {
                    continue;
                }
                $startMonth = (int) ($subject['annual_start_month'] ?? 7);
                $endMonth = (int) ($subject['annual_end_month'] ?? 6);
                $endNextYear = ! empty($subject['annual_end_next_year']);
                break;
            }
        }

        if ($startMonth === null || $startMonth < 1 || $startMonth > 12 || $endMonth === null || $endMonth < 1 || $endMonth > 12) {
            return null;
        }

        $startYear = (int) $fallback->year;
        if ($startYear * 12 + $startMonth < $fallbackKey) {
            $startYear++;
        }

        $yearMonths = CustomBillingPeriod::yearMonths(
            $startYear,
            $startMonth,
            $endMonth,
            $endNextYear,
        );
        if ($yearMonths === []) {
            return null;
        }

        $labels = array_map(
            fn (array $month): string => ((int) $month['y']).'-'.((int) $month['m']),
            $yearMonths,
        );
        $startDate = sprintf('%04d-%02d-01', (int) $yearMonths[0]['y'], (int) $yearMonths[0]['m']);

        $courseMonths = [];
        foreach ($courseIds as $courseId) {
            $courseMonths[$courseId] = $labels;
        }

        $sessions = [];
        foreach ($courseIds as $courseId) {
            foreach (self::defaultSessions($student, [$courseId], $startDate, 'annual', count($labels)) as $session) {
                $sessions[] = $session;
            }
        }
        usort(
            $sessions,
            fn (array $a, array $b): int => $a['date'] <=> $b['date'] ?: $a['course_id'] <=> $b['course_id']
        );

        return [
            'start_date' => $startDate,
            'split' => false,
            'course_months' => $courseMonths,
            'months' => $yearMonths,
            'sessions' => $sessions,
        ];
    }

    /**
     * 目標帳期月是否已有「已繳」列。
     *
     * @param  list<int>  $courseIds
     * @param  list<array{y:int,m:int}>  $months
     */
    public static function hasPaidConflicts(Student $student, array $courseIds, array $months): bool
    {
        if ($courseIds === [] || $months === []) {
            return false;
        }

        $keys = collect($months)
            ->map(fn (array $month): int => ((int) $month['y']) * 12 + (int) $month['m'])
            ->all();

        return Reconciliation::query()
            ->where('student_id', $student->id)
            ->whereIn('course_id', $courseIds)
            ->where('status', 'paid')
            ->whereRaw('(billing_year * 12 + billing_month) in ('.implode(',', array_fill(0, count($keys), '?')).')', $keys)
            ->exists();
    }

    /**
     * 將計價結果寫入 reconciliations（與 store 相同邏輯）。
     *
     * @param  array{
     *   tuition_total:int,
     *   material_total:int,
     *   grand_total:int,
     *   months:list<array{y:int,m:int}>,
     *   lines:list<array<string, mixed>>
     * }  $quote
     * @return string|null 手動輸入的單據編號（空白則 null）
     */
    public static function persistQuote(
        Student $student,
        string $payCycle,
        array $quote,
        int $allowance = 0,
        ?int $feeDiscountId = null,
        ?string $feeDiscountLabel = null,
        ?string $receiptNo = null,
        ?string $paidDate = null,
        ?int $settledByUserId = null,
    ): ?string {
        $months = $quote['months'] ?? [];
        if ($months === [] || ($quote['lines'] ?? []) === []) {
            return null;
        }

        $receiptNo = is_string($receiptNo) ? trim($receiptNo) : null;
        if ($receiptNo === '') {
            $receiptNo = null;
        }

        return DB::transaction(function () use (
            $student,
            $payCycle,
            $quote,
            $allowance,
            $months,
            $feeDiscountId,
            $feeDiscountLabel,
            $receiptNo,
            $paidDate,
            $settledByUserId,
        ): ?string {
            $allowanceLeft = $allowance;
            $paidDate ??= now()->toDateString();
            $settledByUserId ??= auth()->id();

            $courseIds = collect($quote['lines'] ?? [])
                ->pluck('course_id')
                ->map(fn ($id) => (int) $id)
                ->filter()
                ->unique()
                ->values()
                ->all();

            if ($courseIds !== [] && Schema::hasTable('student_course_drops')) {
                StudentCourseDrop::query()
                    ->where('student_id', $student->id)
                    ->whereIn('course_id', $courseIds)
                    ->delete();
            }

            foreach ($quote['lines'] as $line) {
                $tuition = (int) $line['tuition'];
                $material = (int) $line['material'];
                $courseTotal = $tuition + $material;

                $share = $quote['grand_total'] + $allowance > 0
                    ? (int) round($allowance * ($courseTotal / max(1, $quote['tuition_total'] + $quote['material_total'])))
                    : 0;
                $share = min($share, $allowanceLeft);
                $allowanceLeft -= $share;

                /** @var array<string, array{amount:int, attended?:int, baseline?:int}> $tuitionMonths */
                $tuitionMonths = $line['tuition_months'] ?? [];
                /** @var array<string, array{amount:int, days:int}> $materialMonths */
                $materialMonths = $line['material_months'] ?? [];
                $materialNote = $line['material_note'] ?? null;
                /** @var list<array{y:int,m:int}> $lineMonths */
                $lineMonths = $line['billing_months'] ?? $months;

                $monthWeights = [];
                foreach ($lineMonths as $month) {
                    $key = ((int) $month['y']).'-'.((int) $month['m']);
                    $monthWeights[$key] = (int) ($tuitionMonths[$key]['amount'] ?? 0)
                        + (int) ($materialMonths[$key]['amount'] ?? 0);
                }
                $weightSum = array_sum($monthWeights);
                $allowanceByMonth = [];
                $assignedAllowance = 0;
                $keys = array_keys($monthWeights);
                foreach ($keys as $index => $key) {
                    if ($index === count($keys) - 1) {
                        $allowanceByMonth[$key] = max(0, $share - $assignedAllowance);
                    } else {
                        $part = $weightSum > 0
                            ? (int) round($share * ($monthWeights[$key] / $weightSum))
                            : 0;
                        $allowanceByMonth[$key] = $part;
                        $assignedAllowance += $part;
                    }
                }

                foreach ($lineMonths as $index => $month) {
                    $y = (int) $month['y'];
                    $m = (int) $month['m'];
                    $key = $y.'-'.$m;
                    $monthMaterial = (int) ($materialMonths[$key]['amount'] ?? 0);
                    $monthTuition = (int) ($tuitionMonths[$key]['amount'] ?? 0);
                    $monthAllowance = (int) ($allowanceByMonth[$key] ?? 0);
                    $amount = max(0, $monthTuition + $monthMaterial - $monthAllowance);

                    $noteParts = [
                        sprintf('報名計價｜%s｜單價 %s', $line['course_name'], number_format($line['unit_price'])),
                    ];
                    if ($index === 0 && ! empty($line['bundle_name'])) {
                        $noteParts[] = '多科優惠 '.$line['bundle_name'];
                    }
                    if ($monthMaterial > 0) {
                        $days = (int) ($materialMonths[$key]['days'] ?? 0);
                        if (($line['material_unit'] ?? '') === 'class_day' && $days > 0) {
                            $noteParts[] = sprintf('耗材 %d天 %s', $days, number_format($monthMaterial));
                        } else {
                            $noteParts[] = sprintf('教材／耗材 %s', number_format($monthMaterial));
                        }
                    }
                    if ($monthAllowance > 0) {
                        $noteParts[] = sprintf('折讓 %s', number_format($monthAllowance));
                    }
                    if ($index === 0 && is_string($feeDiscountLabel) && $feeDiscountLabel !== '') {
                        $noteParts[] = '優惠 '.$feeDiscountLabel;
                    }
                    if ($index === 0 && is_string($materialNote) && $materialNote !== '') {
                        $noteParts[] = $materialNote;
                    }

                    $payload = [
                        'classroom_id' => null,
                        'expected_amount' => $amount,
                        'paid_amount' => $amount,
                        'paid_date' => $paidDate,
                        'status' => 'paid',
                        'settled_by_user_id' => $settledByUserId,
                        'pay_cycle' => $payCycle,
                        'note' => implode('｜', $noteParts),
                        'receipt_no' => $receiptNo,
                    ];
                    if (Schema::hasColumn('reconciliations', 'fee_discount_id')) {
                        $payload['fee_discount_id'] = $feeDiscountId;
                    }

                    Reconciliation::query()->updateOrCreate(
                        [
                            'student_id' => $student->id,
                            'course_id' => $line['course_id'],
                            'billing_year' => $y,
                            'billing_month' => $m,
                        ],
                        $payload
                    );
                }
            }

            return $receiptNo;
        });
    }
}
