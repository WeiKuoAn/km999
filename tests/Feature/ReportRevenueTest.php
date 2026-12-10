<?php

use App\Models\AcademicYear;
use App\Models\AnnualDepositRecord;
use App\Models\Course;
use App\Models\CourseCategory;
use App\Models\GradeLevel;
use App\Models\Reconciliation;
use App\Models\Student;
use App\Models\User;
use App\Support\PricingGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function reportRevenueCtx(): array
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
    $mathCat = CourseCategory::query()->create([
        'name' => '數學',
        'sort_order' => 1,
    ]);
    $engCat = CourseCategory::query()->create([
        'name' => '英文',
        'sort_order' => 2,
    ]);
    $math = Course::query()->create([
        'course_category_id' => $mathCat->id,
        'name' => '數學課',
        'color' => '#0d9488',
        'status' => 'active',
        'pricing_group' => PricingGroup::CORE,
        'weekdays' => [3],
        'schedules' => [],
    ]);
    $eng = Course::query()->create([
        'course_category_id' => $engCat->id,
        'name' => '英文課',
        'color' => '#2563eb',
        'status' => 'active',
        'pricing_group' => PricingGroup::CORE,
        'weekdays' => [1],
        'schedules' => [],
    ]);
    $admin = User::factory()->create([
        'role' => User::ROLE_SUPER_ADMIN,
        'is_active' => true,
    ]);

    return compact('year', 'g7', 'g8', 'g9', 'mathCat', 'engCat', 'math', 'eng', 'admin');
}

function pieMap(array $slices): array
{
    $out = [];
    foreach ($slices as $slice) {
        $out[(string) $slice['label']] = (int) $slice['value'];
    }

    return $out;
}

test('revenue report totals match months grades and subjects', function () {
    $ctx = reportRevenueCtx();

    $s8 = Student::query()->create([
        'name' => '國二生',
        'student_code' => 'REV-G8',
        'academic_year_id' => $ctx['year']->id,
        'grade_level_id' => $ctx['g8']->id,
        'status' => 'active',
        'school_segment' => 'public',
    ]);
    $s7 = Student::query()->create([
        'name' => '國一生',
        'student_code' => 'REV-G7',
        'academic_year_id' => $ctx['year']->id,
        'grade_level_id' => $ctx['g7']->id,
        'status' => 'active',
        'school_segment' => 'public',
    ]);

    Reconciliation::query()->create([
        'student_id' => $s8->id,
        'course_id' => $ctx['math']->id,
        'pay_cycle' => 'monthly',
        'billing_year' => 2026,
        'billing_month' => 9,
        'expected_amount' => 3000,
        'paid_amount' => 3000,
        'paid_date' => '2026-09-05',
        'status' => 'paid',
    ]);
    Reconciliation::query()->create([
        'student_id' => $s8->id,
        'course_id' => $ctx['eng']->id,
        'pay_cycle' => 'monthly',
        'billing_year' => 2026,
        'billing_month' => 9,
        'expected_amount' => 2000,
        'paid_amount' => 2000,
        'paid_date' => '2026-09-05',
        'status' => 'paid',
    ]);
    Reconciliation::query()->create([
        'student_id' => $s7->id,
        'course_id' => $ctx['math']->id,
        'pay_cycle' => 'monthly',
        'billing_year' => 2026,
        'billing_month' => 10,
        'expected_amount' => 1500,
        'paid_amount' => 1500,
        'paid_date' => '2026-10-05',
        'status' => 'paid',
    ]);
    // 未繳不得計入
    Reconciliation::query()->create([
        'student_id' => $s8->id,
        'course_id' => $ctx['math']->id,
        'pay_cycle' => 'monthly',
        'billing_year' => 2026,
        'billing_month' => 11,
        'expected_amount' => 9999,
        'paid_amount' => 0,
        'paid_date' => null,
        'status' => 'unpaid',
    ]);
    // 其他年份不得計入
    Reconciliation::query()->create([
        'student_id' => $s8->id,
        'course_id' => $ctx['math']->id,
        'pay_cycle' => 'monthly',
        'billing_year' => 2027,
        'billing_month' => 1,
        'expected_amount' => 4000,
        'paid_amount' => 4000,
        'paid_date' => '2027-01-05',
        'status' => 'paid',
    ]);

    $this->actingAs($ctx['admin'])
        ->get(route('reports.index', ['year' => 2026]))
        ->assertOk()
        ->assertInertia(function ($page) {
            $page->component('Reports/Index')
                ->where('year', 2026)
                ->where('yearTotal', 6500);

            $months = collect($page->toArray()['props']['monthRows']);
            expect((int) $months->firstWhere('month', 9)['revenue'])->toBe(5000)
                ->and((int) $months->firstWhere('month', 10)['revenue'])->toBe(1500)
                ->and((int) $months->firstWhere('month', 11)['revenue'])->toBe(0)
                ->and((int) $months->sum('revenue'))->toBe(6500);

            $byGrade = pieMap($page->toArray()['props']['pieByGrade']);
            expect($byGrade['國二'] ?? 0)->toBe(5000)
                ->and($byGrade['國一'] ?? 0)->toBe(1500)
                ->and(array_sum($byGrade))->toBe(6500);

            $bySubject = pieMap($page->toArray()['props']['pieBySubject']);
            expect($bySubject['數學'] ?? 0)->toBe(4500)
                ->and($bySubject['英文'] ?? 0)->toBe(2000)
                ->and(array_sum($bySubject))->toBe(6500);

            return $page;
        });
});

test('revenue by grade uses snapshot after student is promoted', function () {
    $ctx = reportRevenueCtx();

    $student = Student::query()->create([
        'name' => '轉檔營收生',
        'student_code' => 'REV-PROMOTE',
        'academic_year_id' => $ctx['year']->id,
        'grade_level_id' => $ctx['g8']->id,
        'status' => 'active',
        'school_segment' => 'public',
    ]);

    // 國二時已繳
    Reconciliation::query()->create([
        'student_id' => $student->id,
        'course_id' => $ctx['eng']->id,
        'pay_cycle' => 'quarterly',
        'billing_year' => 2026,
        'billing_month' => 9,
        'expected_amount' => 3000,
        'paid_amount' => 3000,
        'paid_date' => '2026-09-05',
        'status' => 'paid',
        'grade_name' => '國二',
    ]);
    // 國二未繳，轉檔後才補收
    $unpaid = Reconciliation::query()->create([
        'student_id' => $student->id,
        'course_id' => $ctx['math']->id,
        'pay_cycle' => 'quarterly',
        'billing_year' => 2026,
        'billing_month' => 12,
        'expected_amount' => 3000,
        'paid_amount' => 0,
        'paid_date' => null,
        'status' => 'unpaid',
        'grade_name' => '國二',
    ]);

    $student->update(['grade_level_id' => $ctx['g9']->id]);
    expect($student->fresh()->gradeLevel?->name)->toBe('國三');

    $unpaid->update([
        'status' => 'paid',
        'paid_amount' => 3000,
        'paid_date' => '2026-12-10',
    ]);
    expect($unpaid->fresh()->grade_name)->toBe('國二');

    $this->actingAs($ctx['admin'])
        ->get(route('reports.index', ['year' => 2026]))
        ->assertOk()
        ->assertInertia(function ($page) {
            $page->component('Reports/Index')->where('yearTotal', 6000);

            $byGrade = pieMap($page->toArray()['props']['pieByGrade']);
            expect($byGrade['國二'] ?? 0)->toBe(6000)
                ->and($byGrade['國三'] ?? 0)->toBe(0);

            $months = collect($page->toArray()['props']['monthRows']);
            expect((int) $months->firstWhere('month', 9)['revenue'])->toBe(3000)
                ->and((int) $months->firstWhere('month', 12)['revenue'])->toBe(3000);

            return $page;
        });
});

test('annual deposits are not included in revenue report', function () {
    $ctx = reportRevenueCtx();

    $student = Student::query()->create([
        'name' => '訂金生',
        'student_code' => 'REV-DEP',
        'academic_year_id' => $ctx['year']->id,
        'grade_level_id' => $ctx['g8']->id,
        'status' => 'active',
        'school_segment' => 'public',
    ]);

    Reconciliation::query()->create([
        'student_id' => $student->id,
        'course_id' => $ctx['math']->id,
        'pay_cycle' => 'monthly',
        'billing_year' => 2026,
        'billing_month' => 8,
        'expected_amount' => 1000,
        'paid_amount' => 1000,
        'paid_date' => '2026-08-01',
        'status' => 'paid',
    ]);

    AnnualDepositRecord::query()->create([
        'student_id' => $student->id,
        'fee_plan_id' => null,
        'fee_label' => '年繳訂金',
        'amount' => 50000,
        'paid_on' => '2026-08-01',
        'note' => '不計入營收',
        'recorded_by_user_id' => $ctx['admin']->id,
    ]);

    $this->actingAs($ctx['admin'])
        ->get(route('reports.index', ['year' => 2026]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Reports/Index')
            ->where('yearTotal', 1000)
        );
});

test('deleted student paid bills still count in revenue report', function () {
    $ctx = reportRevenueCtx();

    $student = Student::query()->create([
        'name' => '已刪營收生',
        'student_code' => 'REV-DEL',
        'academic_year_id' => $ctx['year']->id,
        'grade_level_id' => $ctx['g8']->id,
        'status' => 'active',
        'school_segment' => 'public',
    ]);

    $reco = Reconciliation::query()->create([
        'student_id' => $student->id,
        'course_id' => $ctx['eng']->id,
        'pay_cycle' => 'monthly',
        'billing_year' => 2026,
        'billing_month' => 7,
        'expected_amount' => 2700,
        'paid_amount' => 2700,
        'paid_date' => '2026-07-01',
        'status' => 'paid',
    ]);

    $this->actingAs($ctx['admin'])
        ->delete(route('students.destroy', $student))
        ->assertRedirect();

    expect($reco->fresh()->student_id)->toBeNull()
        ->and($reco->fresh()->grade_name)->toBe('國二');

    $this->actingAs($ctx['admin'])
        ->get(route('reports.index', ['year' => 2026]))
        ->assertOk()
        ->assertInertia(function ($page) {
            $page->component('Reports/Index')->where('yearTotal', 2700);
            $byGrade = pieMap($page->toArray()['props']['pieByGrade']);
            expect($byGrade['國二'] ?? 0)->toBe(2700);

            return $page;
        });
});
