<?php

use App\Models\AcademicYear;
use App\Models\Course;
use App\Models\CourseCategory;
use App\Models\FeePlan;
use App\Models\GradeLevel;
use App\Models\Student;
use App\Models\User;
use App\Support\EnrollmentPricing;
use App\Support\PricingGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function mayHalfAdmin(): User
{
    return User::query()->create([
        'name' => '測試管理員',
        'email' => 'may-half-'.uniqid('', true).'@example.test',
        'password' => bcrypt('password'),
        'role' => 'admin',
        'is_active' => true,
    ]);
}

/**
 * @return array{year: AcademicYear, grade9: GradeLevel, grade8: GradeLevel, course: Course}
 */
function mayHalfCtx(): array
{
    $year = AcademicYear::query()->create([
        'year_code' => '115',
        'name' => '115學年度',
        'is_current' => true,
    ]);
    $grade9 = GradeLevel::query()->create([
        'name' => '國三',
        'code' => 9,
        'is_active' => true,
    ]);
    $grade8 = GradeLevel::query()->create([
        'name' => '國二',
        'code' => 8,
        'is_active' => true,
    ]);
    $category = CourseCategory::query()->create([
        'name' => '國中課程',
        'sort_order' => 1,
    ]);
    $course = Course::query()->create([
        'course_category_id' => $category->id,
        'name' => '英文',
        'color' => '#0d9488',
        'status' => 'active',
        'pricing_group' => PricingGroup::CORE,
        'weekdays' => [2],
        'schedules' => [],
    ]);

    return compact('year', 'grade9', 'grade8', 'course');
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function mayHalfPlanPayload(
    AcademicYear $year,
    GradeLevel $grade,
    Course $course,
    array $overrides = [],
): array {
    return array_merge([
        'academic_year_id' => $year->id,
        'grade_level_id' => $grade->id,
        'course_ids' => [$course->id],
        'group_name' => '國三英文',
        'pricing_group' => PricingGroup::CORE,
        'unit' => 'custom_period',
        'plan_kind' => 'period',
        'per_course_periods' => false,
        'allow_annual' => false,
        'may_half_tuition' => true,
        'session_block_size' => null,
        'list_price' => 0,
        'quarter_price' => null,
        'material_fee' => 0,
        'material_unit' => 'term',
        'sort_order' => 10,
        'is_active' => true,
        'periods' => [
            [
                'course_id' => null,
                'start_month' => 3,
                'end_month' => 5,
                'course_prices' => [
                    $course->id => [
                        'total_price' => 2000,
                        'double_price' => null,
                        'triple_price' => null,
                    ],
                ],
            ],
        ],
        'bundles' => [],
    ], $overrides);
}

test('grade9 period plan can enable may half tuition', function () {
    ['year' => $year, 'grade9' => $grade9, 'course' => $course] = mayHalfCtx();

    $this->actingAs(mayHalfAdmin())
        ->post(route('fee-plans.store'), mayHalfPlanPayload($year, $grade9, $course))
        ->assertRedirect(route('fee-plans.index'));

    $plan = FeePlan::query()->sole();
    expect($plan->may_half_tuition)->toBeTrue();
});

test('non grade9 plan cannot keep may half tuition enabled', function () {
    ['year' => $year, 'grade8' => $grade8, 'course' => $course] = mayHalfCtx();

    $this->actingAs(mayHalfAdmin())
        ->post(route('fee-plans.store'), mayHalfPlanPayload($year, $grade8, $course, [
            'group_name' => '國二英文',
            'may_half_tuition' => true,
        ]))
        ->assertRedirect(route('fee-plans.index'));

    expect(FeePlan::query()->sole()->may_half_tuition)->toBeFalse();
});

test('quarterly quote halves may tuition when flag enabled', function () {
    ['year' => $year, 'grade9' => $grade9, 'course' => $course] = mayHalfCtx();

    $this->actingAs(mayHalfAdmin())
        ->post(route('fee-plans.store'), mayHalfPlanPayload($year, $grade9, $course));

    // 清掉 request 內 subjects cache（同 process 內 store 後再 quote）
    $ref = new ReflectionClass(EnrollmentPricing::class);
    $prop = $ref->getProperty('subjectsByGradeYearCache');
    $prop->setAccessible(true);
    $prop->setValue(null, []);

    $student = Student::query()->create([
        'name' => '五月半價生',
        'academic_year_id' => $year->id,
        'grade_level_id' => $grade9->id,
        'status' => 'active',
    ]);

    $quote = EnrollmentPricing::quote(
        $student->load(['academicYear', 'gradeLevel']),
        [$course->id],
        'quarterly',
        [
            ['date' => '2027-03-01', 'course_id' => $course->id],
            ['date' => '2027-04-01', 'course_id' => $course->id],
            ['date' => '2027-05-01', 'course_id' => $course->id],
        ],
        courseMonths: [
            $course->id => ['2027-3', '2027-4', '2027-5'],
        ],
    );

    // 3、4 月各 2000；5 月 1000
    expect((int) $quote['tuition_total'])->toBe(5000)
        ->and((int) $quote['lines'][0]['tuition_months']['2027-3']['amount'])->toBe(2000)
        ->and((int) $quote['lines'][0]['tuition_months']['2027-4']['amount'])->toBe(2000)
        ->and((int) $quote['lines'][0]['tuition_months']['2027-5']['amount'])->toBe(1000);
});

test('annual preferential quote does not apply may half', function () {
    ['year' => $year, 'grade9' => $grade9, 'course' => $course] = mayHalfCtx();

    $this->actingAs(mayHalfAdmin())
        ->post(route('fee-plans.store'), mayHalfPlanPayload($year, $grade9, $course, [
            'allow_annual' => true,
            'annual_start_month' => 7,
            'annual_end_month' => 6,
            'annual_prices' => [$course->id => 36000],
            'periods' => [
                [
                    'course_id' => null,
                    'start_month' => 7,
                    'end_month' => 6,
                    'course_prices' => [
                        $course->id => [
                            'total_price' => 3000,
                            'double_price' => null,
                            'triple_price' => null,
                        ],
                    ],
                ],
            ],
        ]));

    $ref = new ReflectionClass(EnrollmentPricing::class);
    $prop = $ref->getProperty('subjectsByGradeYearCache');
    $prop->setAccessible(true);
    $prop->setValue(null, []);

    $student = Student::query()->create([
        'name' => '年繳不折五月',
        'academic_year_id' => $year->id,
        'grade_level_id' => $grade9->id,
        'status' => 'active',
    ]);

    $months = [];
    $y = 2026;
    $m = 7;
    for ($i = 0; $i < 12; $i++) {
        $months[] = ['y' => $y, 'm' => $m];
        $m++;
        if ($m > 12) {
            $m = 1;
            $y++;
        }
    }

    $quote = EnrollmentPricing::quote(
        $student->load(['academicYear', 'gradeLevel']),
        [$course->id],
        'annual',
        array_map(
            fn (array $month): array => [
                'date' => sprintf('%04d-%02d-01', $month['y'], $month['m']),
                'course_id' => $course->id,
            ],
            $months,
        ),
        courseMonths: [
            $course->id => array_map(
                fn (array $month): string => $month['y'].'-'.$month['m'],
                $months,
            ),
        ],
    );

    expect((int) $quote['tuition_total'])->toBe(36000)
        ->and((int) $quote['lines'][0]['tuition_months']['2027-5']['amount'])->toBe(3000);
});
