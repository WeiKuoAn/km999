<?php

use App\Models\AcademicYear;
use App\Models\Course;
use App\Models\CourseCategory;
use App\Models\GradeLevel;
use App\Models\Reconciliation;
use App\Models\Student;
use App\Models\User;
use App\Support\PricingGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('editing reconciliation keeps historical grade_name after student promotion', function () {
    $year = AcademicYear::query()->create([
        'year_code' => '115',
        'name' => '115學年度',
        'is_current' => true,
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
    $course = Course::query()->create([
        'course_category_id' => $category->id,
        'name' => '英文課',
        'color' => '#0d9488',
        'status' => 'active',
        'pricing_group' => PricingGroup::CORE,
        'weekdays' => [2],
        'schedules' => [],
    ]);

    $student = Student::query()->create([
        'name' => '年級快照生',
        'student_code' => 'SNAP-G8',
        'academic_year_id' => $year->id,
        'grade_level_id' => $g8->id,
        'status' => 'active',
        'school_segment' => 'public',
    ]);

    $reco = Reconciliation::query()->create([
        'student_id' => $student->id,
        'course_id' => $course->id,
        'pay_cycle' => 'quarterly',
        'billing_year' => 2027,
        'billing_month' => 1,
        'expected_amount' => 3000,
        'paid_amount' => 3000,
        'paid_date' => '2027-01-10',
        'status' => 'paid',
        'note' => '國二時收款',
    ]);

    expect($reco->fresh()->grade_name)->toBe('國二');

    // 轉成國三後再編輯這筆舊帳
    $student->update(['grade_level_id' => $g9->id]);
    $reco->refresh();
    $reco->update([
        'note' => '編輯備註',
        'paid_amount' => 3000,
        'expected_amount' => 3000,
    ]);

    expect($reco->fresh()->grade_name)->toBe('國二')
        ->and($student->fresh()->gradeLevel?->name)->toBe('國三');
});

test('payment list prefers snapshot grade over current student grade', function () {
    $year = AcademicYear::query()->create([
        'year_code' => '115',
        'name' => '115學年度',
        'is_current' => true,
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
    $course = Course::query()->create([
        'course_category_id' => $category->id,
        'name' => '數學課',
        'color' => '#0d9488',
        'status' => 'active',
        'pricing_group' => PricingGroup::CORE,
        'weekdays' => [3],
        'schedules' => [],
    ]);
    $admin = User::query()->create([
        'name' => '管理員',
        'email' => 'grade-snap-'.uniqid('', true).'@example.test',
        'password' => bcrypt('password'),
        'role' => 'admin',
        'is_active' => true,
    ]);

    $student = Student::query()->create([
        'name' => '列表年級生',
        'student_code' => 'SNAP-LIST',
        'academic_year_id' => $year->id,
        'grade_level_id' => $g8->id,
        'status' => 'active',
        'school_segment' => 'public',
    ]);

    Reconciliation::query()->create([
        'student_id' => $student->id,
        'course_id' => $course->id,
        'pay_cycle' => 'quarterly',
        'billing_year' => 2027,
        'billing_month' => 2,
        'expected_amount' => 2800,
        'paid_amount' => 2800,
        'paid_date' => '2027-02-01',
        'status' => 'paid',
    ]);

    $student->update(['grade_level_id' => $g9->id]);

    $this->actingAs($admin)
        ->get(route('student-payments.index', [
            'paid_month' => '2027-02',
            'q' => '列表年級生',
        ]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('StudentPayments/Index')
            ->has('rows.data', 1)
            ->where('rows.data.0.grade_name', '國二')
        );
});
