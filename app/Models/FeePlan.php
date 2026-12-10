<?php

namespace App\Models;

use App\Support\CustomBillingPeriod;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FeePlan extends Model
{
    protected $fillable = [
        'academic_year_id',
        'grade_level_id',
        'group_name',
        'pricing_group',
        'unit',
        'plan_kind',
        'per_course_periods',
        'allow_annual',
        'annual_start_month',
        'annual_end_month',
        'annual_end_next_year',
        'package_total',
        'session_block_size',
        'list_price',
        'quarter_price',
        'quarter_single_price',
        'quarter_double_price',
        'material_fee',
        'material_unit',
        'sort_order',
        'is_active',
        'may_half_tuition',
    ];

    protected function casts(): array
    {
        return [
            'per_course_periods' => 'boolean',
            'allow_annual' => 'boolean',
            'annual_start_month' => 'integer',
            'annual_end_month' => 'integer',
            'annual_end_next_year' => 'boolean',
            'package_total' => 'integer',
            'list_price' => 'integer',
            'quarter_price' => 'integer',
            'quarter_single_price' => 'integer',
            'quarter_double_price' => 'integer',
            'material_fee' => 'integer',
            'session_block_size' => 'integer',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
            'may_half_tuition' => 'boolean',
        ];
    }

    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class);
    }

    public function gradeLevel(): BelongsTo
    {
        return $this->belongsTo(GradeLevel::class);
    }

    public function courses(): BelongsToMany
    {
        return $this->belongsToMany(Course::class)
            ->withPivot('material_fee');
    }

    /** 該科教材費；未分科設定時用方案預設 material_fee */
    public function materialFeeForCourse(int $courseId): int
    {
        // Course->feePlans 載入時，pivot 即該科列
        if (
            isset($this->pivot)
            && $this->pivot->material_fee !== null
            && (! isset($this->pivot->course_id) || (int) $this->pivot->course_id === $courseId)
        ) {
            return max(0, (int) $this->pivot->material_fee);
        }

        $course = $this->relationLoaded('courses')
            ? $this->courses->firstWhere('id', $courseId)
            : $this->courses()->whereKey($courseId)->first();

        if ($course !== null && $course->pivot !== null && $course->pivot->material_fee !== null) {
            return max(0, (int) $course->pivot->material_fee);
        }

        return max(0, (int) ($this->material_fee ?? 0));
    }

    public function periods(): HasMany
    {
        return $this->hasMany(FeePlanPeriod::class)
            ->orderBy('sort_order')
            ->orderBy('start_month');
    }

    public function annualPrices(): HasMany
    {
        return $this->hasMany(FeePlanAnnualPrice::class);
    }

    public function isCustomPeriod(): bool
    {
        return $this->unit === 'custom_period';
    }

    public function isAnnualPackage(): bool
    {
        return ($this->plan_kind ?? 'period') === 'annual_package';
    }

    public function isPeriodPlan(): bool
    {
        return ! $this->isAnnualPackage();
    }

    /** 年繳起始月（未設則 7） */
    public function annualStartMonth(): int
    {
        $month = (int) ($this->annual_start_month ?? 7);

        return $month >= 1 && $month <= 12 ? $month : 7;
    }

    /** 年繳結束月（未設則 6） */
    public function annualEndMonth(): int
    {
        $month = (int) ($this->annual_end_month ?? 6);

        return $month >= 1 && $month <= 12 ? $month : 6;
    }

    /** 年繳結束月是否為隔年（例：7 月～隔年 8 月） */
    public function annualEndNextYear(): bool
    {
        return (bool) $this->annual_end_next_year;
    }

    public function annualMonthCount(): int
    {
        return CustomBillingPeriod::monthCount(
            $this->annualStartMonth(),
            $this->annualEndMonth(),
            $this->annualEndNextYear(),
        );
    }

    /** 該科年繳金額；未開放或未設定則 null */
    public function annualAmountForCourse(int $courseId): ?int
    {
        if (! $this->allow_annual) {
            return null;
        }

        $row = $this->relationLoaded('annualPrices')
            ? $this->annualPrices->firstWhere('course_id', $courseId)
            : $this->annualPrices()->where('course_id', $courseId)->first();

        if ($row === null || (int) $row->amount < 1) {
            return null;
        }

        return (int) $row->amount;
    }

    public function unitLabel(): string
    {
        if ($this->unit === 'custom_period') {
            return '自訂期別';
        }

        if ($this->unit !== 'session_block') {
            return '月';
        }

        $size = (int) ($this->session_block_size ?? 3);

        return $size === 3 ? '季' : $size.'個月';
    }

    /** 列表顯示用：按期顯示一期總額（月價 × 期數） */
    public function periodAmount(int $monthlyPrice): int
    {
        if ($this->unit !== 'session_block') {
            return $monthlyPrice;
        }

        return $monthlyPrice * max(1, (int) ($this->session_block_size ?? 3));
    }

    public function listPriceLabel(): string
    {
        return number_format($this->periodAmount((int) $this->list_price)).'／'.$this->unitLabel();
    }

    public function quarterLabel(): string
    {
        $lines = $this->periodSummaryLines();
        if ($lines === []) {
            $quarterPrice = $this->quarter_single_price ?? $this->quarter_price;

            return $quarterPrice !== null
                ? number_format($this->periodAmount((int) $quarterPrice)).'／'.$this->unitLabel()
                : '—';
        }

        return collect($lines)
            ->map(function (array $line): string {
                if (($line['months'] ?? 0) === 0) {
                    return $line['label'].' '.$line['monthly'];
                }

                return $line['label'].' '.$line['monthly'].'／月（×'.$line['months'].'）';
            })
            ->implode('；');
    }

    /**
     * 列表用：各期單科月價摘要（一行一期）。
     *
     * @return list<array{label:string, monthly:string, months:int}>
     */
    public function periodSummaryLines(): array
    {
        if ($this->isAnnualPackage()) {
            $total = (int) ($this->package_total ?? 0);
            $start = $this->annualStartMonth();
            $end = $this->annualEndMonth();
            $endNextYear = $this->annualEndNextYear();
            $monthCount = CustomBillingPeriod::monthCount($start, $end, $endNextYear);
            $spanLabel = $start === $end && ! $endNextYear
                ? $start.'月'
                : $start.'–'.($endNextYear ? '隔年' : '').$end.'月';

            return [[
                'label' => $spanLabel.' · '.$monthCount.'個月',
                'monthly' => '$'.number_format($total).'（年繳總額）',
                // months=0：列表不套「／月 ×N」版型
                'months' => 0,
            ]];
        }

        if (! $this->isCustomPeriod()) {
            return [];
        }

        $periods = $this->relationLoaded('periods')
            ? $this->periods
            : $this->periods()->with(['coursePrices', 'course:id,name'])->get();
        if ($periods->isEmpty()) {
            return [];
        }

        if ($this->per_course_periods) {
            $courses = $this->relationLoaded('courses')
                ? $this->courses->keyBy('id')
                : $this->courses()->get()->keyBy('id');

            return $periods
                ->groupBy(fn (FeePlanPeriod $period): int => (int) ($period->course_id ?? 0))
                ->flatMap(function ($coursePeriods, $courseId) use ($courses) {
                    $courseName = $courses->get((int) $courseId)?->name
                        ?? $coursePeriods->first()?->course?->name
                        ?? '科目';
                    $parts = $coursePeriods->map(function (FeePlanPeriod $period): string {
                        $monthly = '$'.number_format((int) $period->total_price);

                        return $period->label().' '.$monthly.'／月（×'.$period->monthCount().'）';
                    })->implode('、');

                    return [[
                        'label' => $courseName,
                        'monthly' => $parts,
                        'months' => 0,
                    ]];
                })
                ->values()
                ->all();
        }

        return $periods
            ->map(function (FeePlanPeriod $period): array {
                $months = max(1, $period->monthCount());
                if ($period->relationLoaded('coursePrices') && $period->coursePrices->isNotEmpty()) {
                    $amounts = $period->coursePrices
                        ->pluck('total_price')
                        ->map(fn ($price): int => (int) $price)
                        ->unique()
                        ->sort()
                        ->values();
                    $monthly = $amounts->count() === 1
                        ? '$'.number_format((int) $amounts[0])
                        : '$'.number_format((int) $amounts->first()).'～'.number_format((int) $amounts->last());
                } else {
                    $monthly = '$'.number_format((int) $period->total_price);
                }

                return [
                    'label' => $period->label(),
                    'monthly' => $monthly,
                    'months' => $months,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * 列表用：雙科／多科月價摘要（取各期各科有填的價）。
     *
     * @return list<array{tier:string, monthly:string}>
     */
    public function tierSummaryLines(): array
    {
        if (! $this->isCustomPeriod()) {
            return [];
        }

        $periods = $this->relationLoaded('periods') ? $this->periods : $this->periods()->with('coursePrices')->get();
        $doubles = [];
        $triples = [];

        foreach ($periods as $period) {
            if ($this->per_course_periods || ($period->course_id !== null && (! $period->relationLoaded('coursePrices') || $period->coursePrices->isEmpty()))) {
                if ($period->double_price !== null && (int) $period->double_price > 0) {
                    $doubles[] = (int) $period->double_price;
                }
                if ($period->triple_price !== null && (int) $period->triple_price > 0) {
                    $triples[] = (int) $period->triple_price;
                }

                continue;
            }
            if (! $period->relationLoaded('coursePrices')) {
                continue;
            }
            foreach ($period->coursePrices as $row) {
                if ($row->double_price !== null && (int) $row->double_price > 0) {
                    $doubles[] = (int) $row->double_price;
                }
                if ($row->triple_price !== null && (int) $row->triple_price > 0) {
                    $triples[] = (int) $row->triple_price;
                }
            }
        }

        $formatRange = function (array $amounts): string {
            $unique = collect($amounts)->unique()->sort()->values();
            if ($unique->isEmpty()) {
                return '';
            }
            if ($unique->count() === 1) {
                return '$'.number_format((int) $unique[0]);
            }

            return '$'.number_format((int) $unique->first()).'～'.number_format((int) $unique->last());
        };

        $lines = [];
        if ($doubles !== []) {
            $lines[] = ['tier' => '雙科', 'monthly' => $formatRange($doubles)];
        }
        if ($triples !== []) {
            $lines[] = ['tier' => '多科', 'monthly' => $formatRange($triples)];
        }

        return $lines;
    }

    public function materialLabel(): string
    {
        if ($this->isAnnualPackage()) {
            return '含於方案總額';
        }

        $unit = match ($this->material_unit) {
            'class_day' => '日',
            default => '年（半年）',
        };

        $courses = $this->relationLoaded('courses')
            ? $this->courses
            : $this->courses()->get();

        if ($courses->isNotEmpty()) {
            $fees = $courses
                ->map(fn (Course $course): int => $this->materialFeeForCourse((int) $course->id))
                ->unique()
                ->sort()
                ->values();
            if ($fees->count() > 1) {
                return number_format((int) $fees->first()).'–'.number_format((int) $fees->last()).'／'.$unit.'（分科）';
            }
            if ($fees->count() === 1) {
                return number_format((int) $fees->first()).'／'.$unit;
            }
        }

        return number_format((int) $this->material_fee).'／'.$unit;
    }
}
