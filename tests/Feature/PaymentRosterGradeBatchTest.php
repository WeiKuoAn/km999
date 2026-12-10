<?php

use App\Models\AcademicYear;
use App\Models\Course;
use App\Models\CourseCategory;
use App\Models\FeePlan;
use App\Models\GradeLevel;
use App\Models\PaymentRosterOverride;
use App\Models\Reconciliation;
use App\Models\Student;
use App\Support\PaymentNoticePdf;
use App\Support\PaymentRosterBuilder;
use App\Support\PricingGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * 批次檢查：國一／國二／國三 × 單／雙／多科 × 跨月，涵蓋繳費名單與繳費條 PDF。
 *
 * @return array{
 *   year:AcademicYear,
 *   grades:array<int, GradeLevel>,
 *   english:Course,
 *   math:Course,
 *   chinese:Course
 * }
 */
function gradeBatchCtx(): array
{
    $year = AcademicYear::query()->create([
        'year_code' => '115',
        'name' => '115學年度',
        'is_current' => true,
    ]);

    $grades = [];
    foreach ([
        7 => '國一',
        8 => '國二',
        9 => '國三',
    ] as $code => $name) {
        $grades[$code] = GradeLevel::query()->create([
            'name' => $name,
            'code' => $code,
            'is_active' => true,
            'sort_order' => $code,
        ]);
    }

    $category = CourseCategory::query()->create([
        'name' => '國中課程',
        'sort_order' => 1,
    ]);

    $makeCourse = function (string $name, string $color, int $weekday) use ($category): Course {
        return Course::query()->create([
            'course_category_id' => $category->id,
            'name' => $name,
            'color' => $color,
            'status' => 'active',
            'pricing_group' => PricingGroup::CORE,
            'weekdays' => [$weekday],
            'schedules' => [],
        ]);
    };

    $english = $makeCourse('英文課', '#0d9488', 1);
    $math = $makeCourse('數學課', '#2563eb', 3);
    $chinese = $makeCourse('國文課', '#db2777', 2);

    $plans = [
        ['英文', 3000, 2400, $english],
        ['數學', 3000, 2400, $math],
        ['國文', 1800, 1800, $chinese],
    ];

    foreach ($grades as $grade) {
        foreach ($plans as [$group, $list, $material, $course]) {
            $plan = FeePlan::query()->create([
                'academic_year_id' => $year->id,
                'grade_level_id' => $grade->id,
                'group_name' => $grade->name.$group,
                'pricing_group' => PricingGroup::CORE,
                'unit' => 'month',
                'list_price' => $list,
                'quarter_price' => $list,
                'material_fee' => $material,
                'material_unit' => 'term',
                'sort_order' => 0,
                'is_active' => true,
                'may_half_tuition' => (int) $grade->code === 9,
            ]);
            $plan->courses()->sync([$course->id]);
        }
    }

    return compact('year', 'grades', 'english', 'math', 'chinese');
}

/**
 * @param  list<Course>  $courses
 * @param  list<string>  $monthKeys  e.g. ['2027-1','2027-2']
 * @return array{student:Student, row:array<string,mixed>, lines:array<string,int>, pdf:array<string,mixed>}
 */
function gradeBatchBuildCase(
    AcademicYear $year,
    GradeLevel $grade,
    array $courses,
    array $monthKeys,
    string $label,
): array {
    $courseIds = array_map(fn (Course $c): int => (int) $c->id, $courses);
    $student = Student::query()->create([
        'student_code' => 'GB'.(int) $grade->code.substr(md5($label), 0, 6),
        'name' => $label,
        'academic_year_id' => $year->id,
        'grade_level_id' => $grade->id,
        'status' => 'active',
        'intended_course_ids' => $courseIds,
    ]);

    // 前一期已繳，讓下一期名單出現
    foreach ($courses as $course) {
        $amount = str_contains($course->name, '國文') ? 1800 : 3000;
        foreach ([10, 11, 12] as $month) {
            Reconciliation::query()->create([
                'student_id' => $student->id,
                'course_id' => $course->id,
                'pay_cycle' => 'monthly',
                'billing_year' => 2026,
                'billing_month' => $month,
                'expected_amount' => $amount,
                'paid_amount' => $amount,
                'paid_date' => sprintf('2026-%02d-01', $month),
                'status' => 'paid',
            ]);
        }
    }

    $base = collect(PaymentRosterBuilder::build('', null, '2027-1', (int) $grade->id))
        ->firstWhere('student_id', $student->id);
    expect($base)->not->toBeNull();

    $courseMonths = [];
    foreach ($courses as $course) {
        $courseMonths[(string) $course->id] = $monthKeys;
    }

    [$ey, $em] = array_map('intval', explode('-', $monthKeys[array_key_last($monthKeys)]));
    [$sy, $sm] = array_map('intval', explode('-', $monthKeys[0]));
    $expectedFee = gradeBatchExpectedFee($courses, $monthKeys);

    PaymentRosterOverride::query()->create([
        'student_id' => $student->id,
        'start_year' => (int) $base['start_year'],
        'start_month' => (int) $base['start_month'],
        'end_year' => $ey,
        'end_month' => $em,
        'course_ids' => $courseIds,
        'course_months' => $courseMonths,
        'pay_cycle' => 'monthly',
        'fee' => $expectedFee,
        'original_fee' => (int) $base['fee'],
        'note' => $label,
    ]);

    $row = collect(PaymentRosterBuilder::build('', null, '2027-1', (int) $grade->id))
        ->firstWhere('student_id', $student->id);
    expect($row)->not->toBeNull();

    $lines = [];
    foreach ($row['notice']['subject_lines'] ?? [] as $line) {
        $lines[(string) $line['name']] = (int) ($line['preferential_total'] ?? 0);
    }

    $ref = new \ReflectionClass(PaymentNoticePdf::class);
    $method = $ref->getMethod('normalizeNotice');
    $method->setAccessible(true);
    $pdf = $method->invoke(null, $row['notice']);

    return compact('student', 'row', 'lines', 'pdf') + [
        'expected_fee' => $expectedFee,
        'start' => [$sy, $sm],
        'end' => [$ey, $em],
    ];
}

/**
 * @param  list<Course>  $courses
 * @param  list<string>  $monthKeys
 */
function gradeBatchExpectedFee(array $courses, array $monthKeys): int
{
    $monthCount = count($monthKeys);
    $hasJan = false;
    foreach ($monthKeys as $key) {
        [, $m] = array_map('intval', explode('-', $key));
        if ($m === 1) {
            $hasJan = true;
            break;
        }
    }

    $total = 0;
    foreach ($courses as $course) {
        $isChinese = str_contains($course->name, '國文');
        $tuition = ($isChinese ? 1800 : 3000) * $monthCount;
        $material = 0;
        if ($hasJan) {
            $material = $isChinese ? 900 : 1200;
        }
        $total += $tuition + $material;
    }

    return $total;
}

/**
 * @param  array<string,int>  $lines
 * @param  array<string,mixed>  $pdf
 */
function gradeBatchAssertNoticeAndPdf(
    array $row,
    array $lines,
    array $pdf,
    int $expectedFee,
    array $expectedShortNames,
    int $startY,
    int $startM,
    int $endY,
    int $endM,
): void {
    expect((int) $row['fee'])->toBe($expectedFee)
        ->and((int) ($row['notice']['grand_total'] ?? 0))->toBe($expectedFee)
        ->and((int) array_sum($lines))->toBe($expectedFee)
        ->and((int) ($row['notice']['start_year'] ?? 0))->toBe($startY)
        ->and((int) ($row['notice']['start_month'] ?? 0))->toBe($startM)
        ->and((int) ($row['notice']['end_year'] ?? 0))->toBe($endY)
        ->and((int) ($row['notice']['end_month'] ?? 0))->toBe($endM);

    foreach ($expectedShortNames as $name) {
        expect($lines)->toHaveKey($name)
            ->and($lines[$name])->toBeGreaterThan(0);
    }
    expect(array_keys($lines))->toEqualCanonicalizing($expectedShortNames);

    // 不可出現均分錯帳（多科且金額本應不同時）
    if (count($expectedShortNames) >= 3 && in_array('國文', $expectedShortNames, true)) {
        $unique = array_unique(array_values($lines));
        expect(count($unique))->toBeGreaterThan(1);
    }

    $pdfTotal = (int) str_replace(',', '', (string) ($pdf['grand_total'] ?? '0'));
    expect($pdfTotal)->toBe($expectedFee)
        ->and((string) ($pdf['period_label'] ?? ''))->toContain((string) ($startY - 1911))
        ->and((string) ($pdf['period_label'] ?? ''))->toContain((string) $startM)
        ->and((string) ($pdf['period_label'] ?? ''))->toContain((string) ($endY - 1911))
        ->and((string) ($pdf['period_label'] ?? ''))->toContain((string) $endM);

    $pdfLines = collect($pdf['subject_lines'] ?? []);
    foreach ($expectedShortNames as $name) {
        $line = $pdfLines->firstWhere('name', $name);
        expect($line)->not->toBeNull();
        $amount = (int) str_replace(',', '', (string) ($line['preferential_total'] ?? '0'));
        expect($amount)->toBe($lines[$name]);
    }
}

dataset('grade_batch_cases', function () {
    $monthsSameYear = ['2027-3', '2027-4']; // 無 1 月 → 不收上半年教材
    $monthsCrossYear = ['2026-12', '2027-1', '2027-2']; // 跨年＋1 月教材
    $monthsJanFeb = ['2027-1', '2027-2']; // 畫面常見：1–2 月含教材

    $combos = [
        '單科英文' => ['english'],
        '雙科英數' => ['english', 'math'],
        '多科英數國' => ['english', 'math', 'chinese'],
    ];

    $cases = [];
    foreach ([7 => '國一', 8 => '國二', 9 => '國三'] as $code => $gradeName) {
        foreach ($combos as $comboName => $keys) {
            foreach ([
                '同年跨月' => $monthsSameYear,
                '跨年含教材' => $monthsCrossYear,
                '一二含教材' => $monthsJanFeb,
            ] as $monthLabel => $months) {
                $cases["{$gradeName}/{$comboName}/{$monthLabel}"] = [
                    $code,
                    $keys,
                    $months,
                    "{$gradeName}-{$comboName}-{$monthLabel}",
                ];
            }
        }
    }

    return $cases;
});

test('grade batch roster and notice pdf amounts', function (int $gradeCode, array $courseKeys, array $monthKeys, string $label) {
    ['year' => $year, 'grades' => $grades, 'english' => $english, 'math' => $math, 'chinese' => $chinese] = gradeBatchCtx();

    $map = [
        'english' => $english,
        'math' => $math,
        'chinese' => $chinese,
    ];
    $courses = array_map(fn (string $key): Course => $map[$key], $courseKeys);
    $shortNames = array_map(
        fn (Course $c): string => preg_replace('/(課|班)$/u', '', $c->name) ?: $c->name,
        $courses
    );

    $built = gradeBatchBuildCase($year, $grades[$gradeCode], $courses, $monthKeys, $label);
    [$sy, $sm] = $built['start'];
    [$ey, $em] = $built['end'];

    gradeBatchAssertNoticeAndPdf(
        $built['row'],
        $built['lines'],
        $built['pdf'],
        $built['expected_fee'],
        $shortNames,
        $sy,
        $sm,
        $ey,
        $em,
    );

    // 精確金額：各科＝月費×月數＋（有1月則半年教材）
    $monthCount = count($monthKeys);
    $hasJan = collect($monthKeys)->contains(fn (string $k) => (int) explode('-', $k)[1] === 1);
    foreach ($courses as $course) {
        $short = preg_replace('/(課|班)$/u', '', $course->name) ?: $course->name;
        $isChinese = str_contains($course->name, '國文');
        $expect = ($isChinese ? 1800 : 3000) * $monthCount;
        if ($hasJan) {
            $expect += $isChinese ? 900 : 1200;
        }
        expect($built['lines'][$short])->toBe($expect);
    }
})->with('grade_batch_cases');

test('grade9 may half appears on roster notice for may-inclusive months', function () {
    ['year' => $year, 'grades' => $grades, 'english' => $english] = gradeBatchCtx();
    $grade = $grades[9];

    $student = Student::query()->create([
        'student_code' => 'GB9MAY01',
        'name' => '國三五月折半',
        'academic_year_id' => $year->id,
        'grade_level_id' => $grade->id,
        'status' => 'active',
        'intended_course_ids' => [(int) $english->id],
    ]);

    foreach ([1, 2, 3, 4] as $month) {
        Reconciliation::query()->create([
            'student_id' => $student->id,
            'course_id' => $english->id,
            'pay_cycle' => 'monthly',
            'billing_year' => 2027,
            'billing_month' => $month,
            'expected_amount' => 3000,
            'paid_amount' => 3000,
            'paid_date' => sprintf('2027-%02d-01', $month),
            'status' => 'paid',
        ]);
    }

    $base = collect(PaymentRosterBuilder::build('', null, '2027-5', (int) $grade->id))
        ->firstWhere('student_id', $student->id);
    expect($base)->not->toBeNull();

    // 5 月折半：3000/2 = 1500（無教材閘道月若僅5月）
    PaymentRosterOverride::query()->create([
        'student_id' => $student->id,
        'start_year' => (int) $base['start_year'],
        'start_month' => (int) $base['start_month'],
        'end_year' => 2027,
        'end_month' => 5,
        'course_ids' => [(int) $english->id],
        'course_months' => [
            (string) $english->id => ['2027-5'],
        ],
        'pay_cycle' => 'monthly',
        'fee' => 1500,
        'original_fee' => (int) $base['fee'],
        'note' => '五月折半',
    ]);

    $row = collect(PaymentRosterBuilder::build('', null, '2027-5', (int) $grade->id))
        ->firstWhere('student_id', $student->id);

    expect($row)->not->toBeNull()
        ->and((int) $row['fee'])->toBe(1500);

    $lines = collect($row['notice']['subject_lines'] ?? []);
    expect((int) $lines->sum('preferential_total'))->toBe(1500)
        ->and((int) ($lines->firstWhere('name', '英文')['preferential_total'] ?? 0))->toBe(1500);

    $ref = new \ReflectionClass(PaymentNoticePdf::class);
    $method = $ref->getMethod('normalizeNotice');
    $method->setAccessible(true);
    $pdf = $method->invoke(null, $row['notice']);
    expect((int) str_replace(',', '', (string) $pdf['grand_total']))->toBe(1500);
});
