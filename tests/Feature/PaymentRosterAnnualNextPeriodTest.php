<?php

use App\Models\AcademicYear;
use App\Models\Course;
use App\Models\CourseCategory;
use App\Models\FeePlan;
use App\Models\GradeLevel;
use App\Models\Reconciliation;
use App\Models\Student;
use App\Models\User;
use App\Support\BillingRenewal;
use App\Support\PaymentRosterBuilder;
use App\Support\PricingGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * @return array{year:AcademicYear,grade:GradeLevel,courses:array<int,Course>,student:Student}
 */
function annualRosterCtx(): array
{
    $year = AcademicYear::query()->create([
        'year_code' => '115',
        'name' => '115學年度',
        'is_current' => true,
    ]);
    $grade = GradeLevel::query()->create([
        'name' => '國三',
        'code' => 9,
        'is_active' => true,
        'sort_order' => 9,
    ]);
    $category = CourseCategory::query()->create([
        'name' => '國中課程',
        'sort_order' => 1,
    ]);

    $make = function (string $name) use ($category): Course {
        return Course::query()->create([
            'course_category_id' => $category->id,
            'name' => $name,
            'color' => '#0d9488',
            'status' => 'active',
            'pricing_group' => PricingGroup::CORE,
            'weekdays' => [2],
            'schedules' => [],
        ]);
    };

    $english = $make('英文課');
    $math = $make('數學課');
    $scienceLab = $make('理化科研班');
    $chinese = $make('國文課');
    $social = $make('社會課');

    $package = FeePlan::query()->create([
        'academic_year_id' => $year->id,
        'grade_level_id' => $grade->id,
        'group_name' => '科研科全科年繳',
        'pricing_group' => PricingGroup::CORE,
        'unit' => 'custom_period',
        'plan_kind' => 'annual_package',
        'allow_annual' => true,
        'annual_start_month' => 3,
        'annual_end_month' => 5,
        'annual_end_next_year' => true,
        'package_total' => 136000,
        'list_price' => 0,
        'material_fee' => 0,
        'material_unit' => 'term',
        'sort_order' => 1,
        'is_active' => true,
    ]);
    $package->courses()->sync([
        $english->id,
        $math->id,
        $scienceLab->id,
        $chinese->id,
        $social->id,
    ]);

    // 期別方案（若誤用會推成 7–9）
    $periodPlan = FeePlan::query()->create([
        'academic_year_id' => $year->id,
        'grade_level_id' => $grade->id,
        'group_name' => '英數理',
        'pricing_group' => PricingGroup::CORE,
        'unit' => 'custom_period',
        'plan_kind' => 'period',
        'list_price' => 0,
        'material_fee' => 0,
        'material_unit' => 'term',
        'sort_order' => 2,
        'is_active' => true,
    ]);
    $periodPlan->courses()->sync([
        $english->id => ['material_fee' => 0],
        $math->id => ['material_fee' => 0],
        $scienceLab->id => ['material_fee' => 0],
        $chinese->id => ['material_fee' => 0],
        $social->id => ['material_fee' => 0],
    ]);
    foreach ([[7, 9], [10, 12], [1, 3], [4, 5]] as $i => [$start, $end]) {
        $period = $periodPlan->periods()->create([
            'course_id' => null,
            'start_month' => $start,
            'end_month' => $end,
            'total_price' => 3000,
            'sort_order' => $i,
        ]);
        foreach ([$english, $math, $scienceLab, $chinese, $social] as $course) {
            $period->coursePrices()->create([
                'course_id' => $course->id,
                'total_price' => 3000,
            ]);
        }
    }

    $student = Student::query()->create([
        'student_code' => 'ANNUAL-NEXT-1',
        'name' => '年繳下一期測試',
        'academic_year_id' => $year->id,
        'grade_level_id' => $grade->id,
        'intended_course_ids' => [
            $english->id,
            $math->id,
            $scienceLab->id,
            $chinese->id,
            $social->id,
        ],
        'status' => 'active',
        'school_segment' => 'public',
    ]);

    $admin = User::query()->create([
        'name' => '管理員',
        'email' => 'annual-roster-'.uniqid('', true).'@example.test',
        'password' => bcrypt('password'),
        'role' => 'admin',
        'is_active' => true,
    ]);

    $courseIds = [
        $english->id,
        $math->id,
        $scienceLab->id,
        $chinese->id,
        $social->id,
    ];

    // 已繳年繳 2026/3–2027/5
    $y = 2026;
    $m = 3;
    for ($i = 0; $i < 15; $i++) {
        foreach ($courseIds as $courseId) {
            Reconciliation::query()->create([
                'student_id' => $student->id,
                'course_id' => $courseId,
                'pay_cycle' => 'annual',
                'billing_year' => $y,
                'billing_month' => $m,
                'expected_amount' => 1800,
                'paid_amount' => 1800,
                'paid_date' => '2026-03-01',
                'status' => 'paid',
                'settled_by_user_id' => $admin->id,
                'note' => '年繳測試前置',
            ]);
        }
        $m++;
        if ($m > 12) {
            $m = 1;
            $y++;
        }
    }

    return [
        'year' => $year,
        'grade' => $grade,
        'courses' => compact('english', 'math', 'scienceLab', 'chinese', 'social'),
        'student' => $student,
    ];
}

test('annual next period uses full package span not 7-9 slice', function () {
    ['student' => $student, 'courses' => $courses, 'grade' => $grade] = annualRosterCtx();
    $courseIds = [
        $courses['english']->id,
        $courses['math']->id,
        $courses['scienceLab']->id,
        $courses['chinese']->id,
        $courses['social']->id,
    ];

    $plan = BillingRenewal::perCourseNextPeriod(
        $student->load(['academicYear', 'gradeLevel']),
        $courseIds,
        '2027-06-01',
        'annual',
        true,
    );

    expect($plan['start_date'])->toBe('2028-03-01')
        ->and($plan['months'][0])->toBe(['y' => 2028, 'm' => 3])
        ->and($plan['months'][array_key_last($plan['months'])])->toBe(['y' => 2029, 'm' => 5])
        ->and(count($plan['months']))->toBe(15);

    // 不應出現在 2027-07 名單
    $julyRows = PaymentRosterBuilder::build(null, 2027, '2027-07', (int) $grade->id);
    expect(collect($julyRows)->firstWhere('student_id', $student->id))->toBeNull();

    // 應出現在 2028-03，費用＝方案總額，標籤為年繳完整期
    $marchRows = PaymentRosterBuilder::build(null, 2028, '2028-03', (int) $grade->id);
    $row = collect($marchRows)->firstWhere('student_id', $student->id);
    expect($row)->not->toBeNull()
        ->and($row['pay_cycle'])->toBe('annual')
        ->and($row['fee'])->toBe(136000)
        ->and($row['period_label'])->toBe('3月–隔年5月')
        ->and($row['period_label'])->not->toContain('7–9');
});
