<?php

use App\Models\AcademicYear;
use App\Models\Course;
use App\Models\CourseCategory;
use App\Models\FeePlan;
use App\Models\GradeLevel;
use App\Models\PaymentRosterOverride;
use App\Models\Reconciliation;
use App\Models\Student;
use App\Models\User;
use App\Support\PaymentNoticePdf;
use App\Support\PaymentRosterBuilder;
use App\Support\PricingGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * 對應畫面：國一 英文／數學／國文（2027/1–2）
 * 1月合計 11,100；2月合計 7,800；兩月應收 18,900。
 */
function coreSubjectsCtx(): array
{
    $year = AcademicYear::query()->create([
        'year_code' => '115',
        'name' => '115學年度',
        'is_current' => true,
    ]);
    $grade = GradeLevel::query()->create([
        'name' => '國一',
        'code' => 7,
        'is_active' => true,
        'sort_order' => 7,
    ]);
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

    $makePlan = function (string $group, int $list, int $material, Course $course) use ($year, $grade): FeePlan {
        $plan = FeePlan::query()->create([
            'academic_year_id' => $year->id,
            'grade_level_id' => $grade->id,
            'group_name' => $group,
            'pricing_group' => PricingGroup::CORE,
            'unit' => 'month',
            'list_price' => $list,
            'quarter_price' => $list,
            'material_fee' => $material,
            'material_unit' => 'term',
            'sort_order' => 0,
            'is_active' => true,
        ]);
        $plan->courses()->sync([$course->id]);

        return $plan;
    };

    // 與畫面一致：英／數月學費 3000、教材年 2400（半年 1200）；國文 1800／1800（半年 900）
    $makePlan('英文', 3000, 2400, $english);
    $makePlan('數學', 3000, 2400, $math);
    $makePlan('國文', 1800, 1800, $chinese);

    $student = Student::query()->create([
        'student_code' => '11507117',
        'name' => '魏國安',
        'academic_year_id' => $year->id,
        'grade_level_id' => $grade->id,
        'status' => 'active',
        'intended_course_ids' => [(int) $english->id, (int) $math->id, (int) $chinese->id],
    ]);

    // 前一期已繳，讓 2027/1 成為下一期名單起點
    foreach ([$english, $math, $chinese] as $course) {
        $amount = $course->id === $chinese->id ? 1800 : 3000;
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

    return compact('year', 'grade', 'english', 'math', 'chinese', 'student');
}

test('english math chinese roster notice has non-zero lines for each subject', function () {
    ['grade' => $grade, 'student' => $student] = coreSubjectsCtx();

    $row = collect(PaymentRosterBuilder::build('', null, '2027-1', (int) $grade->id))
        ->firstWhere('student_id', $student->id);

    expect($row)->not->toBeNull();

    $lines = collect($row['notice']['subject_lines'] ?? []);
    $names = $lines->pluck('name')->all();

    expect($names)->toContain('英文')
        ->and($names)->toContain('數學')
        ->and($names)->toContain('國文');

    foreach (['英文', '數學', '國文'] as $name) {
        $line = $lines->firstWhere('name', $name);
        expect($line)->not->toBeNull()
            ->and((int) $line['preferential_total'])->toBeGreaterThan(0);
    }

    expect((int) $lines->sum('preferential_total'))
        ->toBe((int) ($row['notice']['grand_total'] ?? 0))
        ->and((int) ($row['notice']['grand_total'] ?? 0))->toBeGreaterThan(0);
});

test('english math chinese roster override keeps all three notice amounts', function () {
    ['grade' => $grade, 'english' => $english, 'math' => $math, 'chinese' => $chinese, 'student' => $student] = coreSubjectsCtx();

    $row = collect(PaymentRosterBuilder::build('', null, '2027-1', (int) $grade->id))
        ->firstWhere('student_id', $student->id);
    expect($row)->not->toBeNull();

    // 對應畫面：英／數／國 勾 2027/1–2，合計 18900
    $fee = 18900;
    PaymentRosterOverride::query()->create([
        'student_id' => $student->id,
        'start_year' => (int) $row['start_year'],
        'start_month' => (int) $row['start_month'],
        'end_year' => 2027,
        'end_month' => 2,
        'course_ids' => [(int) $english->id, (int) $math->id, (int) $chinese->id],
        'course_months' => [
            (string) $english->id => ['2027-1', '2027-2'],
            (string) $math->id => ['2027-1', '2027-2'],
            (string) $chinese->id => ['2027-1', '2027-2'],
        ],
        'pay_cycle' => 'monthly',
        'fee' => $fee,
        'original_fee' => (int) $row['fee'],
        'material_half_charges' => [
            ['course_id' => (int) $english->id, 'period_year' => 2027, 'period_half' => 'H1', 'amount' => 1200],
            ['course_id' => (int) $math->id, 'period_year' => 2027, 'period_half' => 'H1', 'amount' => 1200],
            ['course_id' => (int) $chinese->id, 'period_year' => 2027, 'period_half' => 'H1', 'amount' => 900],
        ],
        'note' => '英數國 1–2月',
    ]);

    $adjusted = collect(PaymentRosterBuilder::build('', null, '2027-1', (int) $grade->id))
        ->firstWhere('student_id', $student->id);

    $lines = collect($adjusted['notice']['subject_lines'] ?? []);
    $byName = $lines->keyBy('name');

    // 不可均分 6300×3；應為 英7200／數7200／國4500
    expect($adjusted)->not->toBeNull()
        ->and((int) $adjusted['fee'])->toBe($fee)
        ->and((int) ($adjusted['notice']['grand_total'] ?? 0))->toBe($fee)
        ->and($byName->has('英文'))->toBeTrue()
        ->and($byName->has('數學'))->toBeTrue()
        ->and($byName->has('國文'))->toBeTrue()
        ->and((int) $byName['英文']['preferential_total'])->toBe(7200)
        ->and((int) $byName['數學']['preferential_total'])->toBe(7200)
        ->and((int) $byName['國文']['preferential_total'])->toBe(4500)
        ->and((int) $lines->sum('preferential_total'))->toBe($fee);

    $ref = new \ReflectionClass(PaymentNoticePdf::class);
    $method = $ref->getMethod('normalizeNotice');
    $method->setAccessible(true);
    $normalized = $method->invoke(null, $adjusted['notice']);
    $pdfLines = collect($normalized['subject_lines'] ?? []);

    expect($pdfLines)->not->toBeEmpty()
        ->and((string) ($normalized['grand_total'] ?? ''))->toContain('18,900');

    foreach (['英文', '數學', '國文'] as $name) {
        $pdfLine = $pdfLines->firstWhere('name', $name);
        expect($pdfLine)->not->toBeNull();
        $amount = (int) str_replace(',', '', (string) ($pdfLine['preferential_total'] ?? '0'));
        expect($amount)->toBeGreaterThan(0);
    }
});

test('adding math to english chinese roster does not leave math at zero on notice', function () {
    ['grade' => $grade, 'english' => $english, 'math' => $math, 'chinese' => $chinese, 'student' => $student] = coreSubjectsCtx();

    // 原本只有英＋國
    Reconciliation::query()->where('student_id', $student->id)->where('course_id', $math->id)->delete();
    $student->update([
        'intended_course_ids' => [(int) $english->id, (int) $chinese->id],
    ]);

    $row = collect(PaymentRosterBuilder::build('', null, '2027-1', (int) $grade->id))
        ->firstWhere('student_id', $student->id);
    expect($row)->not->toBeNull();
    $before = collect($row['notice']['subject_lines'] ?? [])->pluck('name')->all();
    expect($before)->toContain('英文')
        ->and($before)->toContain('國文')
        ->and($before)->not->toContain('數學');

    PaymentRosterOverride::query()->create([
        'student_id' => $student->id,
        'start_year' => (int) $row['start_year'],
        'start_month' => (int) $row['start_month'],
        'end_year' => 2027,
        'end_month' => 2,
        'course_ids' => [(int) $english->id, (int) $math->id, (int) $chinese->id],
        'course_months' => [
            (string) $english->id => ['2027-1', '2027-2'],
            (string) $math->id => ['2027-1', '2027-2'],
            (string) $chinese->id => ['2027-1', '2027-2'],
        ],
        'fee' => 18900,
        'original_fee' => (int) $row['fee'],
        'note' => '加修數學',
    ]);

    $adjusted = collect(PaymentRosterBuilder::build('', null, '2027-1', (int) $grade->id))
        ->firstWhere('student_id', $student->id);
    $byName = collect($adjusted['notice']['subject_lines'] ?? [])->keyBy('name');

    expect($byName->has('數學'))->toBeTrue()
        ->and((int) $byName['數學']['preferential_total'])->toBe(7200)
        ->and((int) $byName['英文']['preferential_total'])->toBe(7200)
        ->and((int) $byName['國文']['preferential_total'])->toBe(4500)
        ->and((int) collect($adjusted['notice']['subject_lines'])->sum('preferential_total'))->toBe(18900)
        // 明確不是均分
        ->and((int) $byName['英文']['preferential_total'])->not->toBe(6300);
});

test('student payment create page loads english math chinese subjects', function () {
    ['english' => $english, 'math' => $math, 'chinese' => $chinese, 'student' => $student] = coreSubjectsCtx();
    $admin = User::query()->create([
        'name' => '收款測試管理員',
        'email' => 'core-subjects-'.uniqid('', true).'@example.test',
        'password' => bcrypt('password'),
        'role' => 'admin',
        'is_active' => true,
    ]);

    $this->actingAs($admin)
        ->get(route('student-payments.create', [
            'student_id' => $student->id,
            'start_date' => '2027-01-01',
        ]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('StudentPayments/Create')
            ->has('subjects')
            ->where('subjects', function ($subjects) use ($english, $math, $chinese) {
                $ids = collect($subjects)->pluck('id')->map(fn ($id) => (int) $id)->all();

                return in_array((int) $english->id, $ids, true)
                    && in_array((int) $math->id, $ids, true)
                    && in_array((int) $chinese->id, $ids, true);
            })
        );
});
