<?php

use App\Models\AcademicYear;
use App\Models\Course;
use App\Models\CourseCategory;
use App\Models\FeeDiscount;
use App\Models\FeePlan;
use App\Models\GradeLevel;
use App\Models\PaymentRosterOverride;
use App\Models\Reconciliation;
use App\Models\Student;
use App\Models\User;
use App\Support\PaymentRosterBuilder;
use App\Support\PricingGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function rosterOverrideAdmin(): User
{
    return User::query()->create([
        'name' => '名單金額管理員',
        'email' => 'roster-override-'.uniqid('', true).'@example.test',
        'password' => bcrypt('password'),
        'role' => 'admin',
        'is_active' => true,
    ]);
}

function rosterOverrideCtx(): array
{
    $year = AcademicYear::query()->create([
        'year_code' => '115',
        'name' => '115學年度',
        'is_current' => true,
    ]);
    $grade = GradeLevel::query()->create([
        'name' => '國二',
        'code' => 8,
        'is_active' => true,
        'sort_order' => 8,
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
    $plan = FeePlan::query()->create([
        'academic_year_id' => $year->id,
        'grade_level_id' => $grade->id,
        'group_name' => '數學',
        'pricing_group' => PricingGroup::CORE,
        'unit' => 'month',
        'list_price' => 3200,
        'material_fee' => 0,
        'material_unit' => 'term',
        'sort_order' => 0,
        'is_active' => true,
    ]);
    $plan->courses()->sync([$math->id]);

    $student = Student::query()->create([
        'student_code' => 'OV001',
        'name' => '調價測試',
        'academic_year_id' => $year->id,
        'grade_level_id' => $grade->id,
        'status' => 'active',
    ]);

    foreach ([7, 8, 9] as $month) {
        Reconciliation::query()->create([
            'student_id' => $student->id,
            'course_id' => $math->id,
            'pay_cycle' => 'quarterly',
            'billing_year' => 2026,
            'billing_month' => $month,
            'expected_amount' => 3200,
            'paid_amount' => 3200,
            'paid_date' => sprintf('2026-%02d-01', $month),
            'status' => 'paid',
        ]);
    }

    return compact('year', 'grade', 'math', 'student');
}

test('roster override changes displayed fee without creating payment', function () {
    ['grade' => $grade, 'student' => $student] = rosterOverrideCtx();
    $admin = rosterOverrideAdmin();

    $before = PaymentRosterBuilder::build('', null, '2026-10', (int) $grade->id);
    $row = collect($before)->firstWhere('student_id', $student->id);
    expect($row)->not->toBeNull();
    $estimated = (int) $row['fee'];
    expect($estimated)->toBeGreaterThan(0);

    $this->actingAs($admin)
        ->post(route('payment-lists.fee-override.store'), [
            'student_id' => $student->id,
            'start_year' => (int) $row['start_year'],
            'start_month' => (int) $row['start_month'],
            'end_year' => (int) $row['end_year'],
            'end_month' => (int) $row['end_month'],
            'fee' => 19999,
            'original_fee' => $estimated,
            'note' => '兄弟優惠',
            'grade_level_id' => $grade->id,
            'period_start' => '2026-10',
        ])
        ->assertRedirect()
        ->assertSessionHas('success');

    expect(PaymentRosterOverride::query()->count())->toBe(1);
    expect(Reconciliation::query()->where('status', 'unpaid')->count())->toBe(0);

    $after = PaymentRosterBuilder::build('', null, '2026-10', (int) $grade->id);
    $adjusted = collect($after)->firstWhere('student_id', $student->id);
    expect($adjusted)->not->toBeNull()
        ->and((int) $adjusted['fee'])->toBe(19999)
        ->and($adjusted['fee_overridden'])->toBeTrue()
        ->and((int) $adjusted['estimated_fee'])->toBe($estimated)
        ->and((string) $adjusted['note'])->toContain('兄弟優惠');

    $noticeLines = $adjusted['notice']['subject_lines'] ?? [];
    expect($noticeLines)->not->toBeEmpty()
        ->and((int) ($adjusted['notice']['grand_total'] ?? 0))->toBe(19999)
        ->and((int) collect($noticeLines)->sum('preferential_total'))->toBe(19999);
});

test('roster override course months update notice study period', function () {
    ['grade' => $grade, 'math' => $math, 'student' => $student] = rosterOverrideCtx();

    $row = collect(PaymentRosterBuilder::build('', null, '2026-10', (int) $grade->id))
        ->firstWhere('student_id', $student->id);
    expect($row)->not->toBeNull();

    $startY = (int) $row['start_year'];
    $startM = (int) $row['start_month'];
    $cid = (string) $math->id;

    PaymentRosterOverride::query()->create([
        'student_id' => $student->id,
        'start_year' => $startY,
        'start_month' => $startM,
        'end_year' => 2027,
        'end_month' => 2,
        'course_ids' => [(int) $math->id],
        'course_months' => [
            $cid => ['2026-12', '2027-1', '2027-2'],
        ],
        'fee' => 17100,
        'original_fee' => (int) $row['fee'],
    ]);

    $adjusted = collect(PaymentRosterBuilder::build('', null, '2026-10', (int) $grade->id))
        ->firstWhere('student_id', $student->id);

    expect($adjusted)->not->toBeNull()
        ->and((int) $adjusted['end_year'])->toBe(2027)
        ->and((int) $adjusted['end_month'])->toBe(2)
        ->and((int) $adjusted['notice']['start_year'])->toBe(2026)
        ->and((int) $adjusted['notice']['start_month'])->toBe(12)
        ->and((int) $adjusted['notice']['end_year'])->toBe(2027)
        ->and((int) $adjusted['notice']['end_month'])->toBe(2);

    // 確保 PDF normalize 會用到更新後年月
    $ref = new ReflectionClass(\App\Support\PaymentNoticePdf::class);
    $method = $ref->getMethod('normalizeNotice');
    $method->setAccessible(true);
    $normalized = $method->invoke(null, $adjusted['notice']);
    expect((string) $normalized['period_label'])->toContain('2 月');
});

test('roster override adding subject splits notice amount not zero', function () {
    ['year' => $year, 'grade' => $grade, 'math' => $math, 'student' => $student] = rosterOverrideCtx();

    $category = CourseCategory::query()->firstOrFail();
    $science = Course::query()->create([
        'course_category_id' => $category->id,
        'name' => '理化課',
        'color' => '#059669',
        'status' => 'active',
        'pricing_group' => PricingGroup::CORE,
        'weekdays' => [3],
        'schedules' => [],
    ]);
    $sciPlan = FeePlan::query()->create([
        'academic_year_id' => $year->id,
        'grade_level_id' => $grade->id,
        'group_name' => '理化',
        'pricing_group' => PricingGroup::CORE,
        'unit' => 'month',
        'list_price' => 3000,
        'material_fee' => 0,
        'material_unit' => 'term',
        'sort_order' => 2,
        'is_active' => true,
    ]);
    $sciPlan->courses()->sync([$science->id]);

    // 原本只修理化：清掉 helper 建的數學已繳，改成理化已繳
    Reconciliation::query()->where('student_id', $student->id)->delete();
    foreach ([7, 8, 9] as $month) {
        Reconciliation::query()->create([
            'student_id' => $student->id,
            'course_id' => $science->id,
            'pay_cycle' => 'quarterly',
            'billing_year' => 2026,
            'billing_month' => $month,
            'expected_amount' => 3000,
            'paid_amount' => 3000,
            'paid_date' => sprintf('2026-%02d-01', $month),
            'status' => 'paid',
        ]);
    }
    $student->update([
        'intended_course_ids' => [(int) $science->id],
    ]);

    $row = collect(PaymentRosterBuilder::build('', null, '2026-10', (int) $grade->id))
        ->firstWhere('student_id', $student->id);
    expect($row)->not->toBeNull();
    $beforeNames = collect($row['notice']['subject_lines'] ?? [])->pluck('name')->all();
    expect($beforeNames)->toBe(['理化']);

    // 手動加數學（總額含兩科）
    PaymentRosterOverride::query()->create([
        'student_id' => $student->id,
        'start_year' => (int) $row['start_year'],
        'start_month' => (int) $row['start_month'],
        'end_year' => (int) $row['end_year'],
        'end_month' => (int) $row['end_month'],
        'course_ids' => [(int) $science->id, (int) $math->id],
        'course_months' => [
            (string) $science->id => ['2026-10', '2026-11', '2026-12'],
            (string) $math->id => ['2026-10', '2026-11', '2026-12'],
        ],
        'fee' => 20400,
        'original_fee' => (int) $row['fee'],
        'note' => '加修數學',
    ]);

    $adjusted = collect(PaymentRosterBuilder::build('', null, '2026-10', (int) $grade->id))
        ->firstWhere('student_id', $student->id);

    $lines = collect($adjusted['notice']['subject_lines'] ?? []);
    $byName = $lines->keyBy('name');

    expect($adjusted['subjects_label'])->toContain('理化')
        ->and($adjusted['subjects_label'])->toContain('數學')
        ->and($byName->has('理化'))->toBeTrue()
        ->and($byName->has('數學'))->toBeTrue()
        ->and((int) $byName['數學']['preferential_total'])->toBeGreaterThan(0)
        ->and((int) $byName['理化']['preferential_total'])->toBeGreaterThan(0)
        ->and((int) ($adjusted['notice']['grand_total'] ?? 0))->toBe(20400)
        ->and((int) $lines->sum('preferential_total'))->toBe(20400);
});

test('roster override course ids rebuild notice subject lines', function () {
    ['year' => $year, 'grade' => $grade, 'math' => $math, 'student' => $student] = rosterOverrideCtx();

    $category = CourseCategory::query()->firstOrFail();
    $english = Course::query()->create([
        'course_category_id' => $category->id,
        'name' => '英文課',
        'color' => '#db2777',
        'status' => 'active',
        'pricing_group' => PricingGroup::CORE,
        'weekdays' => [4],
        'schedules' => [],
    ]);
    $engPlan = FeePlan::query()->create([
        'academic_year_id' => $year->id,
        'grade_level_id' => $grade->id,
        'group_name' => '英文',
        'pricing_group' => PricingGroup::CORE,
        'unit' => 'month',
        'list_price' => 3000,
        'material_fee' => 0,
        'material_unit' => 'term',
        'sort_order' => 1,
        'is_active' => true,
    ]);
    $engPlan->courses()->sync([$english->id]);

    // 已繳數學 7–9；再補英文已繳，使下一期名單含兩科
    foreach ([7, 8, 9] as $month) {
        Reconciliation::query()->create([
            'student_id' => $student->id,
            'course_id' => $english->id,
            'pay_cycle' => 'quarterly',
            'billing_year' => 2026,
            'billing_month' => $month,
            'expected_amount' => 3000,
            'paid_amount' => 3000,
            'paid_date' => sprintf('2026-%02d-01', $month),
            'status' => 'paid',
        ]);
    }
    $student->update([
        'intended_course_ids' => [(int) $math->id, (int) $english->id],
    ]);

    $row = collect(PaymentRosterBuilder::build('', null, '2026-10', (int) $grade->id))
        ->firstWhere('student_id', $student->id);
    expect($row)->not->toBeNull();
    $beforeNames = collect($row['notice']['subject_lines'] ?? [])
        ->pluck('name')
        ->all();
    expect($beforeNames)->toContain('數學')
        ->and($beforeNames)->toContain('英文');

    // 手動改成只收英文
    PaymentRosterOverride::query()->create([
        'student_id' => $student->id,
        'start_year' => (int) $row['start_year'],
        'start_month' => (int) $row['start_month'],
        'end_year' => (int) $row['end_year'],
        'end_month' => (int) $row['end_month'],
        'course_ids' => [(int) $english->id],
        'course_months' => [
            (string) $english->id => ['2026-10', '2026-11', '2026-12'],
        ],
        'fee' => 9000,
        'original_fee' => (int) $row['fee'],
        'note' => '改只收英文',
    ]);

    $adjusted = collect(PaymentRosterBuilder::build('', null, '2026-10', (int) $grade->id))
        ->firstWhere('student_id', $student->id);

    $lines = $adjusted['notice']['subject_lines'] ?? [];
    $names = collect($lines)->pluck('name')->all();

    expect($adjusted['subjects_label'])->toBe('英文')
        ->and($names)->toBe(['英文'])
        ->and($names)->not->toContain('數學')
        ->and((int) ($adjusted['notice']['grand_total'] ?? 0))->toBe(9000)
        ->and((int) collect($lines)->sum('preferential_total'))->toBe(9000);
});

test('roster list can filter manually adjusted rows', function () {
    ['grade' => $grade, 'student' => $student] = rosterOverrideCtx();
    $admin = rosterOverrideAdmin();

    $row = collect(PaymentRosterBuilder::build('', null, '2026-10', (int) $grade->id))
        ->firstWhere('student_id', $student->id);
    expect($row)->not->toBeNull();

    PaymentRosterOverride::query()->create([
        'student_id' => $student->id,
        'start_year' => (int) $row['start_year'],
        'start_month' => (int) $row['start_month'],
        'fee' => 18888,
        'original_fee' => (int) $row['fee'],
        'note' => '測試篩選',
    ]);

    $this->actingAs($admin)
        ->get(route('payment-lists.index', [
            'grade_level_id' => $grade->id,
            'period_start' => '2026-10',
            'manual_adjusted' => '1',
        ]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('StudentPayments/Roster')
            ->where('total_count', 1)
            ->where('filters.manual_adjusted', '1')
            ->has('rows.data', 1)
            ->where('rows.data.0.fee_overridden', true)
            ->where('rows.data.0.student_id', $student->id)
        );

    $this->actingAs($admin)
        ->get(route('payment-lists.index', [
            'grade_level_id' => $grade->id,
            'period_start' => '2026-10',
            'manual_adjusted' => '0',
        ]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('StudentPayments/Roster')
            ->where('total_count', 0)
            ->where('filters.manual_adjusted', '0')
            ->has('rows.data', 0)
        );
});

test('roster edit restores saved discount and allowance', function () {
    ['grade' => $grade, 'math' => $math, 'student' => $student] = rosterOverrideCtx();
    $admin = rosterOverrideAdmin();

    $row = collect(PaymentRosterBuilder::build('', null, '2026-10', (int) $grade->id))
        ->firstWhere('student_id', $student->id);
    expect($row)->not->toBeNull();

    $discount = FeeDiscount::query()->create([
        'name' => '%',
        'type' => FeeDiscount::TYPE_PERCENT,
        'value' => 40,
        'is_active' => true,
        'sort_order' => 1,
    ]);

    $this->actingAs($admin)
        ->post(route('payment-lists.fee-override.store'), [
            'student_id' => $student->id,
            'start_year' => (int) $row['start_year'],
            'start_month' => (int) $row['start_month'],
            'end_year' => (int) $row['end_year'],
            'end_month' => (int) $row['end_month'],
            'fee' => 11320,
            'original_fee' => (int) $row['fee'],
            'allowance' => 5880,
            'fee_discount_id' => $discount->id,
            'pay_cycle' => 'quarterly',
            'course_ids' => [$math->id],
            'grade_level_id' => $grade->id,
            'period_start' => '2026-10',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $override = PaymentRosterOverride::query()->first();
    expect($override)->not->toBeNull()
        ->and((int) $override->allowance)->toBe(5880)
        ->and((int) $override->fee_discount_id)->toBe((int) $discount->id)
        ->and((int) $override->fee)->toBe(11320);

    $this->actingAs($admin)
        ->get(route('student-payments.create', [
            'student_id' => $student->id,
            'embed' => 1,
            'roster_edit' => 1,
            'roster_fee' => 11320,
            'roster_start_year' => (int) $row['start_year'],
            'roster_start_month' => (int) $row['start_month'],
            'pay_cycle' => 'quarterly',
            'course_ids' => [$math->id],
            'start_date' => sprintf('%04d-%02d-01', (int) $row['start_year'], (int) $row['start_month']),
        ]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('StudentPayments/Create')
            ->where('roster_edit', true)
            ->where('roster_allowance', 5880)
            ->where('roster_fee_discount_id', $discount->id)
            ->where('roster_fee', 11320));
});

test('clear roster override restores estimate', function () {
    ['grade' => $grade, 'student' => $student] = rosterOverrideCtx();
    $admin = rosterOverrideAdmin();

    $row = collect(PaymentRosterBuilder::build('', null, '2026-10', (int) $grade->id))
        ->firstWhere('student_id', $student->id);
    expect($row)->not->toBeNull();

    PaymentRosterOverride::query()->create([
        'student_id' => $student->id,
        'start_year' => (int) $row['start_year'],
        'start_month' => (int) $row['start_month'],
        'fee' => 1111,
        'original_fee' => (int) $row['fee'],
    ]);

    $this->actingAs($admin)
        ->delete(route('payment-lists.fee-override.destroy'), [
            'student_id' => $student->id,
            'start_year' => (int) $row['start_year'],
            'start_month' => (int) $row['start_month'],
            'grade_level_id' => $grade->id,
            'period_start' => '2026-10',
        ])
        ->assertRedirect();

    expect(PaymentRosterOverride::query()->count())->toBe(0);
    $restored = collect(PaymentRosterBuilder::build('', null, '2026-10', (int) $grade->id))
        ->firstWhere('student_id', $student->id);
    expect($restored)->not->toBeNull()
        ->and((bool) ($restored['fee_overridden'] ?? false))->toBeFalse()
        ->and((int) $restored['fee'])->toBe((int) $row['fee']);
});
