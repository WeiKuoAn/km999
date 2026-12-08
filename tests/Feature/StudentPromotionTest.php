<?php

use App\Models\AcademicYear;
use App\Models\Course;
use App\Models\CourseCategory;
use App\Models\FeePlan;
use App\Models\GradeLevel;
use App\Models\Reconciliation;
use App\Models\Student;
use App\Models\StudentCourseDrop;
use App\Models\StudentPromotionLog;
use App\Models\User;
use App\Support\PricingGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function promotionAdmin(): User
{
    return User::query()->create([
        'name' => '轉檔管理員',
        'email' => 'promo-'.uniqid('', true).'@example.test',
        'password' => bcrypt('password'),
        'role' => 'admin',
        'is_active' => true,
    ]);
}

/**
 * @return array{
 *   year:AcademicYear,
 *   g7:GradeLevel,
 *   g8:GradeLevel,
 *   g9:GradeLevel,
 *   category:CourseCategory,
 *   math:Course,
 *   chinese:Course,
 *   biology:Course
 * }
 */
function promotionGradesCtx(): array
{
    $year = AcademicYear::query()->create([
        'year_code' => '115',
        'name' => '115學年度',
        'is_current' => true,
    ]);
    $g7 = GradeLevel::query()->create([
        'name' => '國一',
        'code' => 7,
        'is_active' => true,
        'sort_order' => 7,
    ]);
    $g8 = GradeLevel::query()->create([
        'name' => '國二',
        'code' => 8,
        'is_active' => true,
        'sort_order' => 8,
    ]);
    $g9 = GradeLevel::query()->create([
        'name' => '國三',
        'code' => 9,
        'is_active' => true,
        'sort_order' => 9,
    ]);
    $category = CourseCategory::query()->create([
        'name' => '國中課程',
        'sort_order' => 1,
    ]);
    $math = Course::query()->create([
        'course_category_id' => $category->id,
        'name' => '數學課',
        'color' => '#2563eb',
        'status' => 'active',
        'pricing_group' => PricingGroup::CORE,
        'weekdays' => [2],
        'schedules' => [],
    ]);
    $chinese = Course::query()->create([
        'course_category_id' => $category->id,
        'name' => '國文課',
        'color' => '#0d9488',
        'status' => 'active',
        'pricing_group' => PricingGroup::CORE,
        'weekdays' => [3],
        'schedules' => [],
    ]);
    $biology = Course::query()->create([
        'course_category_id' => $category->id,
        'name' => '生物課',
        'color' => '#16a34a',
        'status' => 'active',
        'pricing_group' => PricingGroup::CORE,
        'weekdays' => [4],
        'schedules' => [],
    ]);

    return compact('year', 'g7', 'g8', 'g9', 'category', 'math', 'chinese', 'biology');
}

function attachFeePlan(AcademicYear $year, GradeLevel $grade, Course $course, string $groupName = '數學'): FeePlan
{
    $plan = FeePlan::query()->create([
        'academic_year_id' => $year->id,
        'grade_level_id' => $grade->id,
        'group_name' => $groupName,
        'pricing_group' => PricingGroup::CORE,
        'unit' => 'month',
        'list_price' => 3200,
        'material_fee' => 0,
        'material_unit' => 'term',
        'sort_order' => 0,
        'is_active' => true,
    ]);
    $plan->courses()->sync([$course->id]);

    return $plan;
}

function seedPaidMonths(Student $student, Course $course, array $months = [10, 11, 12]): void
{
    foreach ($months as $month) {
        Reconciliation::query()->create([
            'student_id' => $student->id,
            'course_id' => $course->id,
            'pay_cycle' => 'quarterly',
            'billing_year' => 2026,
            'billing_month' => $month,
            'expected_amount' => 3200,
            'paid_amount' => 3200,
            'paid_date' => sprintf('2026-%02d-01', $month),
            'status' => 'paid',
        ]);
    }
}

test('g7 to g8 auto promote updates grade code courses and log', function () {
    $ctx = promotionGradesCtx();
    ['year' => $year, 'g7' => $g7, 'g8' => $g8, 'math' => $math] = $ctx;
    attachFeePlan($year, $g7, $math, '國一數學');
    attachFeePlan($year, $g8, $math, '國二數學');

    $student = Student::query()->create([
        'name' => '自動帶課生',
        'student_code' => '11507021',
        'academic_year_id' => $year->id,
        'grade_level_id' => $g7->id,
        'status' => 'active',
    ]);
    seedPaidMonths($student, $math);
    $admin = promotionAdmin();

    $this->actingAs($admin)
        ->get(route('student-promotions.index', [
            'from_grade_level_id' => $g7->id,
            'to_grade_level_id' => $g8->id,
        ]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('StudentPromotions/Index')
            ->has('preview', 1)
            ->where('preview.0.id', $student->id)
            ->where('preview.0.action', 'promote')
            ->where('preview.0.course_mode', 'auto')
            ->where('preview.0.new_student_code', '11508021'));

    $this->actingAs($admin)
        ->post(route('student-promotions.store'), [
            'from_grade_level_id' => $g7->id,
            'to_grade_level_id' => $g8->id,
            'status' => 'active',
            'student_ids' => [$student->id],
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors()
        ->assertSessionHas('success');

    $student->refresh();
    expect((int) $student->grade_level_id)->toBe($g8->id)
        ->and($student->student_code)->toBe('11508021')
        ->and($student->intended_course_ids)->toBe([(int) $math->id]);

    $log = StudentPromotionLog::query()->where('student_id', $student->id)->first();
    expect($log)->not->toBeNull()
        ->and($log->action)->toBe('promote')
        ->and($log->course_mode)->toBe('auto')
        ->and($log->old_student_code)->toBe('11507021')
        ->and($log->new_student_code)->toBe('11508021')
        ->and($log->from_grade_name)->toBe('國一')
        ->and($log->to_grade_name)->toBe('國二')
        ->and($log->previous_course_ids)->toBe([(int) $math->id])
        ->and($log->new_course_ids)->toBe([(int) $math->id]);
});

test('g7 to g8 manual promote requires course selection when subject missing in target', function () {
    $ctx = promotionGradesCtx();
    ['year' => $year, 'g7' => $g7, 'g8' => $g8, 'math' => $math, 'chinese' => $chinese] = $ctx;
    // 國一有數學；國二只有國文 → 數學無法自動延續
    attachFeePlan($year, $g7, $math, '國一數學');
    attachFeePlan($year, $g8, $chinese, '國二國文');

    $student = Student::query()->create([
        'name' => '需手動選課生',
        'student_code' => '11507033',
        'academic_year_id' => $year->id,
        'grade_level_id' => $g7->id,
        'status' => 'active',
    ]);
    seedPaidMonths($student, $math);
    $admin = promotionAdmin();

    $this->actingAs($admin)
        ->get(route('student-promotions.index', [
            'from_grade_level_id' => $g7->id,
            'to_grade_level_id' => $g8->id,
        ]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('preview.0.course_mode', 'manual')
            ->where('preview.0.id', $student->id));

    $this->actingAs($admin)
        ->from(route('student-promotions.index', [
            'from_grade_level_id' => $g7->id,
            'to_grade_level_id' => $g8->id,
        ]))
        ->post(route('student-promotions.store'), [
            'from_grade_level_id' => $g7->id,
            'to_grade_level_id' => $g8->id,
            'status' => 'active',
            'student_ids' => [$student->id],
        ])
        ->assertRedirect()
        ->assertSessionHasErrors('course_selections.'.$student->id);

    $student->refresh();
    expect((int) $student->grade_level_id)->toBe($g7->id)
        ->and($student->student_code)->toBe('11507033');
});

test('g7 to g8 manual promote applies selected courses and drops old subject', function () {
    $ctx = promotionGradesCtx();
    ['year' => $year, 'g7' => $g7, 'g8' => $g8, 'math' => $math, 'chinese' => $chinese] = $ctx;
    attachFeePlan($year, $g7, $math, '國一數學');
    attachFeePlan($year, $g8, $chinese, '國二國文');

    $student = Student::query()->create([
        'name' => '手動選課完成',
        'student_code' => '11507044',
        'academic_year_id' => $year->id,
        'grade_level_id' => $g7->id,
        'status' => 'active',
    ]);
    seedPaidMonths($student, $math);
    $admin = promotionAdmin();

    $this->actingAs($admin)
        ->post(route('student-promotions.store'), [
            'from_grade_level_id' => $g7->id,
            'to_grade_level_id' => $g8->id,
            'status' => 'active',
            'student_ids' => [$student->id],
            'course_selections' => [
                [
                    'student_id' => $student->id,
                    'course_ids' => [$chinese->id],
                ],
            ],
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors()
        ->assertSessionHas('success');

    $student->refresh();
    expect((int) $student->grade_level_id)->toBe($g8->id)
        ->and($student->student_code)->toBe('11508044')
        ->and($student->intended_course_ids)->toBe([(int) $chinese->id]);

    expect(StudentCourseDrop::query()
        ->where('student_id', $student->id)
        ->where('course_id', $math->id)
        ->exists())->toBeTrue();

    expect(StudentCourseDrop::query()
        ->where('student_id', $student->id)
        ->where('course_id', $chinese->id)
        ->exists())->toBeFalse();

    $log = StudentPromotionLog::query()->where('student_id', $student->id)->first();
    expect($log)->not->toBeNull()
        ->and($log->course_mode)->toBe('manual')
        ->and($log->previous_course_ids)->toBe([(int) $math->id])
        ->and($log->new_course_ids)->toBe([(int) $chinese->id]);
});

test('batch promote keeps sequences and avoids duplicate student codes', function () {
    $ctx = promotionGradesCtx();
    ['year' => $year, 'g7' => $g7, 'g8' => $g8, 'math' => $math] = $ctx;
    attachFeePlan($year, $g7, $math);
    attachFeePlan($year, $g8, $math, '國二數學');

    $a = Student::query()->create([
        'name' => '同批甲',
        'student_code' => '11507001',
        'academic_year_id' => $year->id,
        'grade_level_id' => $g7->id,
        'status' => 'active',
    ]);
    $b = Student::query()->create([
        'name' => '同批乙',
        'student_code' => '11507002',
        'academic_year_id' => $year->id,
        'grade_level_id' => $g7->id,
        'status' => 'active',
    ]);
    seedPaidMonths($a, $math);
    seedPaidMonths($b, $math);
    $admin = promotionAdmin();

    $this->actingAs($admin)
        ->post(route('student-promotions.store'), [
            'from_grade_level_id' => $g7->id,
            'to_grade_level_id' => $g8->id,
            'status' => 'active',
            'student_ids' => [$a->id, $b->id],
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $a->refresh();
    $b->refresh();
    expect($a->student_code)->toBe('11508001')
        ->and($b->student_code)->toBe('11508002')
        ->and((int) $a->grade_level_id)->toBe($g8->id)
        ->and((int) $b->grade_level_id)->toBe($g8->id)
        ->and(StudentPromotionLog::query()->count())->toBe(2);
});

test('g9 graduate marks graduated and writes log', function () {
    $ctx = promotionGradesCtx();
    ['year' => $year, 'g9' => $g9] = $ctx;

    $student = Student::query()->create([
        'name' => '畢業生',
        'student_code' => '11509088',
        'academic_year_id' => $year->id,
        'grade_level_id' => $g9->id,
        'status' => 'active',
    ]);
    $admin = promotionAdmin();

    $this->actingAs($admin)
        ->post(route('student-promotions.store'), [
            'from_grade_level_id' => $g9->id,
            'graduate' => true,
            'status' => 'active',
            'student_ids' => [$student->id],
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors()
        ->assertSessionHas('success');

    $student->refresh();
    expect($student->status)->toBe('graduated')
        ->and($student->student_code)->toBe('11509088');

    $log = StudentPromotionLog::query()->where('student_id', $student->id)->first();
    expect($log)->not->toBeNull()
        ->and($log->action)->toBe('graduate')
        ->and($log->to_grade_name)->toBe('已畢業')
        ->and($log->new_status)->toBe('graduated');
});

test('non g9 cannot graduate', function () {
    $ctx = promotionGradesCtx();
    ['year' => $year, 'g8' => $g8] = $ctx;

    $student = Student::query()->create([
        'name' => '國二不可畢業',
        'student_code' => '11508077',
        'academic_year_id' => $year->id,
        'grade_level_id' => $g8->id,
        'status' => 'active',
    ]);
    $admin = promotionAdmin();

    $this->actingAs($admin)
        ->from(route('student-promotions.index', [
            'from_grade_level_id' => $g8->id,
            'graduate' => 1,
        ]))
        ->post(route('student-promotions.store'), [
            'from_grade_level_id' => $g8->id,
            'graduate' => true,
            'status' => 'active',
            'student_ids' => [$student->id],
        ])
        ->assertRedirect()
        ->assertSessionHas('error');

    $student->refresh();
    expect($student->status)->toBe('active');
    expect(StudentPromotionLog::query()->count())->toBe(0);
});

test('promote without target grade is rejected', function () {
    $ctx = promotionGradesCtx();
    ['year' => $year, 'g7' => $g7] = $ctx;

    $student = Student::query()->create([
        'name' => '缺新年級',
        'student_code' => '11507055',
        'academic_year_id' => $year->id,
        'grade_level_id' => $g7->id,
        'status' => 'active',
    ]);
    $admin = promotionAdmin();

    $this->actingAs($admin)
        ->post(route('student-promotions.store'), [
            'from_grade_level_id' => $g7->id,
            'graduate' => false,
            'status' => 'active',
            'student_ids' => [$student->id],
        ])
        ->assertSessionHasErrors('to_grade_level_id');

    $student->refresh();
    expect((int) $student->grade_level_id)->toBe($g7->id);
});
