<?php

namespace App\Http\Controllers;

use App\Jobs\GeneratePaymentNoticesPdfJob;
use App\Models\Course;
use App\Models\FeeDiscount;
use App\Models\FeePlan;
use App\Models\GradeLevel;
use App\Models\PaymentRosterOverride;
use App\Models\Reconciliation;
use App\Models\Student;
use App\Models\StudentMaterialPayment;
use App\Models\User;
use App\Support\BillingRenewal;
use App\Support\CustomBillingPeriod;
use App\Support\EnrollmentPricing;
use App\Support\Grade9AnnualPackage;
use App\Support\MaterialHalfYear;
use App\Support\PaymentNoticeExport;
use App\Support\PaymentNoticePdf;
use App\Support\PaymentRosterBuilder;
use App\Support\PromotionCourses;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class StudentPaymentController extends Controller
{
    public function index(Request $request): Response
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'in:all,unpaid,paid,cancelled'],
            'billing_month' => ['nullable', 'string', 'regex:/^\d{4}-\d{2}$/'],
            'paid_month' => ['nullable', 'string', 'regex:/^\d{4}-\d{2}$/'],
        ]);

        $q = trim((string) ($validated['q'] ?? ''));
        $status = (string) ($validated['status'] ?? 'all');
        $billingMonth = trim((string) ($validated['billing_month'] ?? ''));
        $paidMonth = trim((string) ($validated['paid_month'] ?? ''));

        $billingYear = null;
        $billingMonthNum = null;
        $billingKey = null;
        if ($billingMonth !== '' && preg_match('/^(\d{4})-(\d{2})$/', $billingMonth, $m)) {
            $billingYear = (int) $m[1];
            $billingMonthNum = (int) $m[2];
            if ($billingMonthNum >= 1 && $billingMonthNum <= 12) {
                $billingKey = $billingYear * 12 + $billingMonthNum;
            } else {
                $billingMonth = '';
                $billingYear = null;
                $billingMonthNum = null;
            }
        } else {
            $billingMonth = '';
        }

        $paidYear = null;
        $paidMonthNum = null;
        if ($paidMonth !== '' && preg_match('/^(\d{4})-(\d{2})$/', $paidMonth, $m)) {
            $paidYear = (int) $m[1];
            $paidMonthNum = (int) $m[2];
            if ($paidMonthNum < 1 || $paidMonthNum > 12) {
                $paidMonth = '';
                $paidYear = null;
                $paidMonthNum = null;
            }
        } else {
            $paidMonth = '';
        }

        $batchDateSql = 'COALESCE(DATE(reconciliations.paid_date), DATE(reconciliations.created_at))';
        $payCycleSql = "COALESCE(reconciliations.pay_cycle, 'quarterly')";
        $payerKeySql = "COALESCE(CAST(reconciliations.student_id AS CHAR), CONCAT('s:', COALESCE(reconciliations.student_code, ''), ':', COALESCE(reconciliations.student_name, '')))";
        $batchKeySql = "COALESCE(reconciliations.receipt_no, CONCAT('L:', {$payerKeySql}, ':', {$batchDateSql}, ':', {$payCycleSql}))";
        $studentCodeSql = 'COALESCE(students.student_code, reconciliations.student_code)';
        $studentNameSql = "COALESCE(students.name, reconciliations.student_name, '—')";
        // 優先用入帳時年級快照（轉檔後不可被現在年級蓋掉）
        $gradeNameSql = "COALESCE(NULLIF(reconciliations.grade_name, ''), grade_levels.name)";

        $query = Reconciliation::query()
            ->leftJoin('students', 'students.id', '=', 'reconciliations.student_id')
            ->leftJoin('grade_levels', 'grade_levels.id', '=', 'students.grade_level_id')
            ->leftJoin('users as settled_users', 'settled_users.id', '=', 'reconciliations.settled_by_user_id')
            ->selectRaw("
                MAX(reconciliations.id) as id,
                reconciliations.student_id,
                {$studentCodeSql} as student_code,
                {$studentNameSql} as student_name,
                {$gradeNameSql} as grade_name,
                {$payCycleSql} as pay_cycle,
                {$batchDateSql} as batch_date,
                MAX(reconciliations.receipt_no) as receipt_no,
                MIN(reconciliations.billing_year * 12 + reconciliations.billing_month) as start_key,
                MAX(reconciliations.billing_year * 12 + reconciliations.billing_month) as end_key,
                SUM(reconciliations.expected_amount) as expected_total,
                SUM(reconciliations.paid_amount) as paid_total,
                COUNT(DISTINCT reconciliations.course_id) as course_count,
                MAX(reconciliations.paid_date) as paid_date,
                MAX(settled_users.name) as settled_by_name,
                CASE
                    WHEN SUM(CASE WHEN reconciliations.status = 'paid' THEN 1 ELSE 0 END) = COUNT(*) THEN 'paid'
                    WHEN SUM(CASE WHEN reconciliations.status = 'cancelled' THEN 1 ELSE 0 END) = COUNT(*) THEN 'cancelled'
                    WHEN SUM(CASE WHEN reconciliations.status = 'unpaid' THEN 1 ELSE 0 END) = COUNT(*) THEN 'unpaid'
                    ELSE 'partial'
                END as group_status
            ")
            ->groupBy([
                'reconciliations.student_id',
                DB::raw($studentCodeSql),
                DB::raw($studentNameSql),
                DB::raw($gradeNameSql),
                DB::raw($payCycleSql),
                DB::raw($batchDateSql),
                DB::raw($batchKeySql),
            ]);

        $this->restrictReconciliationsForTeacher($query);

        if ($q !== '') {
            $query->where(function ($builder) use ($q): void {
                $builder->where('students.name', 'like', '%'.$q.'%')
                    ->orWhere('students.student_code', 'like', '%'.$q.'%')
                    ->orWhere('reconciliations.student_name', 'like', '%'.$q.'%')
                    ->orWhere('reconciliations.student_code', 'like', '%'.$q.'%')
                    ->orWhere('reconciliations.receipt_no', 'like', '%'.$q.'%');
            });
        }

        if ($paidYear !== null && $paidMonthNum !== null) {
            $query->whereNotNull('reconciliations.paid_date')
                ->whereYear('reconciliations.paid_date', $paidYear)
                ->whereMonth('reconciliations.paid_date', $paidMonthNum);
        }

        if ($billingKey !== null) {
            // 帳期區間涵蓋指定月份（例如季繳 7–9 會被「2026-08」找到）
            $query->havingRaw(
                'MIN(reconciliations.billing_year * 12 + reconciliations.billing_month) <= ?
                 AND MAX(reconciliations.billing_year * 12 + reconciliations.billing_month) >= ?',
                [$billingKey, $billingKey]
            );
        }

        if ($status === 'paid') {
            $query->havingRaw(
                "SUM(CASE WHEN reconciliations.status = 'paid' THEN 1 ELSE 0 END) = COUNT(*)"
            );
        } elseif ($status === 'cancelled') {
            $query->havingRaw(
                "SUM(CASE WHEN reconciliations.status = 'cancelled' THEN 1 ELSE 0 END) = COUNT(*)"
            );
        } elseif ($status === 'unpaid') {
            $query->havingRaw(
                "SUM(CASE WHEN reconciliations.status = 'paid' THEN 1 ELSE 0 END) < COUNT(*)
                AND SUM(CASE WHEN reconciliations.status = 'cancelled' THEN 1 ELSE 0 END) < COUNT(*)"
            );
        }

        $summaryQuery = Reconciliation::query();
        $this->restrictReconciliationsForTeacher($summaryQuery);
        if ($q !== '') {
            $summaryQuery->where(function ($builder) use ($q): void {
                $builder->where('student_name', 'like', '%'.$q.'%')
                    ->orWhere('student_code', 'like', '%'.$q.'%')
                    ->orWhere('receipt_no', 'like', '%'.$q.'%')
                    ->orWhereHas('student', function ($studentQuery) use ($q): void {
                        $studentQuery->where('name', 'like', '%'.$q.'%')
                            ->orWhere('student_code', 'like', '%'.$q.'%');
                    });
            });
        }
        if ($paidYear !== null && $paidMonthNum !== null) {
            $summaryQuery->whereNotNull('paid_date')
                ->whereYear('paid_date', $paidYear)
                ->whereMonth('paid_date', $paidMonthNum);
        }
        if ($billingYear !== null && $billingMonthNum !== null) {
            $summaryQuery->where('billing_year', $billingYear)
                ->where('billing_month', $billingMonthNum);
        }

        $unpaidTotal = (int) (clone $summaryQuery)->where('status', 'unpaid')->sum('expected_amount');
        $paidTotal = (int) (clone $summaryQuery)->where('status', 'paid')->sum('paid_amount');

        $rows = $query
            ->orderByDesc('end_key')
            ->orderByRaw('MAX(reconciliations.id) DESC')
            ->paginate(50)
            ->withQueryString()
            ->through(function (Reconciliation $row): array {
                $startKey = (int) $row->start_key;
                $endKey = (int) $row->end_key;
                $startYear = intdiv($startKey - 1, 12);
                $startMonth = (($startKey - 1) % 12) + 1;
                $endYear = intdiv($endKey - 1, 12);
                $endMonth = (($endKey - 1) % 12) + 1;

                return [
                    'id' => (int) $row->id,
                    'student_id' => $row->student_id !== null ? (int) $row->student_id : null,
                    'student_code' => $row->student_code,
                    'student_name' => $row->student_name ?? '—',
                    'grade_name' => $row->grade_name,
                    'start_year' => $startYear,
                    'start_month' => $startMonth,
                    'end_year' => $endYear,
                    'end_month' => $endMonth,
                    'period_label' => $startKey === $endKey
                        ? sprintf('%d/%d', $startYear, $startMonth)
                        : sprintf('%d/%d — %d/%d', $startYear, $startMonth, $endYear, $endMonth),
                    'expected_total' => (int) $row->expected_total,
                    'paid_total' => (int) $row->paid_total,
                    'course_count' => (int) $row->course_count,
                    'paid_date' => $row->paid_date?->toDateString(),
                    'receipt_no' => $row->receipt_no,
                    'status' => $row->group_status,
                    'settled_by_name' => $row->settled_by_name ?? '—',
                    'pay_cycle' => $row->pay_cycle,
                ];
            });

        return Inertia::render('StudentPayments/Index', [
            'rows' => $rows,
            'summary' => [
                'unpaid_total' => $unpaidTotal,
                'paid_total' => $paidTotal,
            ],
            'filters' => [
                'q' => $q,
                'status' => $status,
                'billing_month' => $billingMonth,
                'paid_month' => $paidMonth,
            ],
        ]);
    }

    /**
     * 繳費名單：已繳過費、但下一期尚未繳的學生（例：已繳 7–9 → 列出 10–12）。
     * 須先選年級與帳期起始月再產生，避免一次掃全校。
     */
    public function roster(Request $request): Response
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:255'],
            'grade_level_id' => ['nullable', 'integer', 'exists:grade_levels,id'],
            'period_start' => ['nullable', 'string', 'regex:/^(\d{4}-\d{1,2})$/'],
            'manual_adjusted' => ['nullable', 'string', 'in:0,1'],
        ]);

        $q = trim((string) ($validated['q'] ?? ''));
        $gradeLevelId = isset($validated['grade_level_id']) ? (int) $validated['grade_level_id'] : null;
        $periodStart = PaymentRosterBuilder::normalizePeriodStart(
            isset($validated['period_start']) ? (string) $validated['period_start'] : null
        );
        $manualAdjusted = isset($validated['manual_adjusted'])
            ? (string) $validated['manual_adjusted']
            : '';
        $previewed = $gradeLevelId !== null && $periodStart !== null && $periodStart !== 'all';

        if ($previewed) {
            $result = PaymentRosterBuilder::buildRoster(
                $q === '' ? null : $q,
                null,
                $periodStart,
                $gradeLevelId,
            );
            $allRows = $this->filterRosterRowsForTeacher($result['rows']);
            $allRows = $this->filterRosterRowsByManualAdjusted($allRows, $manualAdjusted);
        } else {
            $allRows = [];
        }

        $page = max(1, (int) $request->input('page', 1));
        $perPage = 50;
        $slice = array_slice($allRows, ($page - 1) * $perPage, $perPage);
        $paginator = new LengthAwarePaginator(
            $slice,
            count($allRows),
            $perPage,
            $page,
            [
                'path' => $request->url(),
                'query' => $request->query(),
            ]
        );

        return Inertia::render('StudentPayments/Roster', [
            'rows' => $paginator,
            'total_count' => count($allRows),
            'previewed' => $previewed,
            'grade_levels' => GradeLevel::query()
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('code')
                ->get(['id', 'name'])
                ->map(fn (GradeLevel $g): array => [
                    'id' => (int) $g->id,
                    'name' => (string) $g->name,
                ])
                ->values()
                ->all(),
            'period_options' => $gradeLevelId !== null
                ? PaymentRosterBuilder::periodOptionsForGrade($gradeLevelId, $q === '' ? null : $q)
                : [],
            'filters' => [
                'q' => $q,
                'grade_level_id' => $gradeLevelId === null ? '' : (string) $gradeLevelId,
                'period_start' => $periodStart ?? '',
                'manual_adjusted' => $manualAdjusted,
            ],
        ]);
    }

    /**
     * 調整繳費名單（科目／月份／金額），不開帳、不確認收款。
     */
    public function storeRosterOverride(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'student_id' => ['required', 'integer', 'exists:students,id'],
            'start_year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'start_month' => ['required', 'integer', 'min:1', 'max:12'],
            'end_year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'end_month' => ['nullable', 'integer', 'min:1', 'max:12'],
            'fee' => ['required', 'integer', 'min:0'],
            'original_fee' => ['nullable', 'integer', 'min:0'],
            'allowance' => ['nullable', 'integer', 'min:0'],
            'fee_discount_id' => ['nullable', 'integer', 'exists:fee_discounts,id'],
            'note' => ['nullable', 'string', 'max:500'],
            'pay_cycle' => ['nullable', 'string', 'in:monthly,quarterly,annual'],
            'course_ids' => ['nullable', 'array'],
            'course_ids.*' => ['integer', 'exists:courses,id'],
            'course_months' => ['nullable', 'array'],
            'course_months.*' => ['array'],
            'course_months.*.*' => ['string', 'regex:/^\d{4}-\d{1,2}$/'],
            'material_half_charges' => ['nullable', 'array'],
            'material_half_charges.*.course_id' => ['required_with:material_half_charges', 'integer'],
            'material_half_charges.*.period_year' => ['required_with:material_half_charges', 'integer'],
            'material_half_charges.*.period_half' => ['required_with:material_half_charges', 'string'],
            'material_half_charges.*.amount' => ['required_with:material_half_charges', 'integer', 'min:0'],
            'q' => ['nullable', 'string', 'max:255'],
            'grade_level_id' => ['nullable', 'integer', 'exists:grade_levels,id'],
            'period_start' => ['nullable', 'string', 'regex:/^(\d{4}-\d{1,2})$/'],
            'manual_adjusted' => ['nullable', 'string', 'in:0,1'],
            'embed' => ['nullable', 'boolean'],
        ]);

        $note = isset($validated['note']) ? trim((string) $validated['note']) : null;
        $courseIds = array_values(array_unique(array_map('intval', $validated['course_ids'] ?? [])));
        $courseMonths = [];
        foreach ($validated['course_months'] ?? [] as $cid => $keys) {
            $courseMonths[(string) (int) $cid] = array_values(array_unique(array_map('strval', $keys)));
        }

        // 若有月份資料，用月份推算結束年月
        $endYear = isset($validated['end_year']) ? (int) $validated['end_year'] : null;
        $endMonth = isset($validated['end_month']) ? (int) $validated['end_month'] : null;
        $allMonthKeys = [];
        foreach ($courseMonths as $keys) {
            foreach ($keys as $key) {
                $allMonthKeys[] = $key;
            }
        }
        if ($allMonthKeys !== []) {
            sort($allMonthKeys, SORT_STRING);
            $last = $allMonthKeys[array_key_last($allMonthKeys)];
            [$ey, $em] = array_map('intval', explode('-', $last));
            $endYear = $ey;
            $endMonth = $em;
        }

        $feeDiscountId = isset($validated['fee_discount_id'])
            ? (int) $validated['fee_discount_id']
            : null;

        PaymentRosterOverride::query()->updateOrCreate(
            [
                'student_id' => (int) $validated['student_id'],
                'start_year' => (int) $validated['start_year'],
                'start_month' => (int) $validated['start_month'],
            ],
            [
                'end_year' => $endYear,
                'end_month' => $endMonth,
                'course_ids' => $courseIds === [] ? null : $courseIds,
                'course_months' => $courseMonths === [] ? null : $courseMonths,
                'pay_cycle' => $validated['pay_cycle'] ?? null,
                'material_half_charges' => $validated['material_half_charges'] ?? null,
                'fee' => (int) $validated['fee'],
                'original_fee' => isset($validated['original_fee'])
                    ? (int) $validated['original_fee']
                    : null,
                'allowance' => (int) ($validated['allowance'] ?? 0),
                'fee_discount_id' => $feeDiscountId,
                'note' => $note === '' ? null : $note,
                'updated_by_user_id' => auth()->id(),
            ]
        );

        $params = array_filter([
            'q' => $validated['q'] ?? null,
            'grade_level_id' => $validated['grade_level_id'] ?? null,
            'period_start' => $validated['period_start'] ?? null,
            'manual_adjusted' => $validated['manual_adjusted'] ?? null,
        ], fn ($v) => $v !== null && $v !== '');

        if ($request->boolean('embed')) {
            return to_route('student-payments.create', [
                'student_id' => (int) $validated['student_id'],
                'embed' => 1,
                'roster_edit' => 1,
                'saved' => 1,
                'start_date' => sprintf(
                    '%04d-%02d-01',
                    (int) $validated['start_year'],
                    (int) $validated['start_month']
                ),
                'roster_start_year' => (int) $validated['start_year'],
                'roster_start_month' => (int) $validated['start_month'],
                'pay_cycle' => $validated['pay_cycle'] ?? null,
                'course_ids' => $courseIds,
            ])->with('success', '已儲存到繳費名單（尚未收款）。');
        }

        return to_route('payment-lists.index', $params)
            ->with('success', '已儲存到繳費名單（尚未收款）。');
    }

    /** 清除繳費名單手動金額，恢復試算 */
    public function clearRosterOverride(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'student_id' => ['required', 'integer', 'exists:students,id'],
            'start_year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'start_month' => ['required', 'integer', 'min:1', 'max:12'],
            'q' => ['nullable', 'string', 'max:255'],
            'grade_level_id' => ['nullable', 'integer', 'exists:grade_levels,id'],
            'period_start' => ['nullable', 'string', 'regex:/^(\d{4}-\d{1,2})$/'],
            'manual_adjusted' => ['nullable', 'string', 'in:0,1'],
        ]);

        PaymentRosterOverride::query()
            ->where('student_id', (int) $validated['student_id'])
            ->where('start_year', (int) $validated['start_year'])
            ->where('start_month', (int) $validated['start_month'])
            ->delete();

        return to_route('payment-lists.index', array_filter([
            'q' => $validated['q'] ?? null,
            'grade_level_id' => $validated['grade_level_id'] ?? null,
            'period_start' => $validated['period_start'] ?? null,
            'manual_adjusted' => $validated['manual_adjusted'] ?? null,
        ], fn ($v) => $v !== null && $v !== ''))->with('success', '已恢復試算金額。');
    }

    /** 繳費名單紙本 PDF（瀏覽器列印／另存 PDF） */
    public function rosterPdf(Request $request)
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:255'],
            'grade_level_id' => ['required', 'integer', 'exists:grade_levels,id'],
            'period_start' => ['required', 'string', 'regex:/^(\d{4}-\d{1,2})$/'],
            'manual_adjusted' => ['nullable', 'string', 'in:0,1'],
        ]);

        $q = trim((string) ($validated['q'] ?? ''));
        $gradeLevelId = (int) $validated['grade_level_id'];
        $periodStart = PaymentRosterBuilder::normalizePeriodStart((string) $validated['period_start']);
        if ($periodStart === null || $periodStart === 'all') {
            abort(422, '請選擇帳期起始月。');
        }

        $rows = PaymentRosterBuilder::build(
            $q === '' ? null : $q,
            null,
            $periodStart,
            $gradeLevelId,
        );
        $rows = $this->filterRosterRowsForTeacher($rows);
        $rows = $this->filterRosterRowsByManualAdjusted(
            $rows,
            isset($validated['manual_adjusted']) ? (string) $validated['manual_adjusted'] : '',
        );

        $gradeName = GradeLevel::query()->whereKey($gradeLevelId)->value('name');

        return response()->view('payment-lists.print', [
            'gradeSheets' => $this->groupRosterRowsByGrade($rows),
            'generatedAt' => now()->format('Y-m-d H:i'),
            'yearLabel' => ($gradeName ?: '').' · '.$periodStart,
            'q' => $q,
        ]);
    }

    /**
     * 單筆繳費條：同步輸出 PDF。
     * 多筆請走背景匯出 startRosterNoticeExport。
     */
    public function rosterNoticePdf(Request $request): HttpResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:255'],
            'grade_level_id' => ['nullable', 'integer', 'exists:grade_levels,id'],
            'student_id' => ['required', 'integer', 'exists:students,id'],
            'period_start' => ['required', 'string', 'regex:/^(\d{4}-\d{1,2})$/'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $items = PaymentNoticeExport::buildItems(
            isset($validated['q']) ? trim((string) $validated['q']) : null,
            null,
            PaymentRosterBuilder::normalizePeriodStart((string) $validated['period_start']),
            $user,
            (int) $validated['student_id'],
            isset($validated['grade_level_id']) ? (int) $validated['grade_level_id'] : null,
        );

        if ($items === []) {
            abort(404, '目前沒有可匯出的繳費條。');
        }

        if (function_exists('set_time_limit')) {
            @set_time_limit(120);
        }
        @ini_set('memory_limit', '512M');

        $pdf = PaymentNoticePdf::render($items);
        $filename = $items[0]['filename'].'.pdf';

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.rawurlencode($filename).'"; filename*=UTF-8\'\''.rawurlencode($filename),
        ]);
    }

    /** 背景產生多筆繳費條 PDF */
    public function startRosterNoticeExport(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:255'],
            'grade_level_id' => ['required', 'integer', 'exists:grade_levels,id'],
            'period_start' => ['required', 'string', 'regex:/^(\d{4}-\d{1,2})$/'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $exportId = (string) Str::uuid();
        $periodStart = PaymentRosterBuilder::normalizePeriodStart((string) $validated['period_start']);
        if ($periodStart === null) {
            return response()->json(['message' => '請選擇帳期起始月。'], 422);
        }

        Cache::put(PaymentNoticeExport::cacheKey($exportId), [
            'status' => 'queued',
            'user_id' => $user->id,
            'message' => '已排入背景產生，請稍候…',
        ], now()->addHours(2));

        // afterResponse：瀏覽器先拿到回應，再開背景產 PDF（不需另開 queue worker）
        GeneratePaymentNoticesPdfJob::dispatch(
            $exportId,
            $user->id,
            isset($validated['q']) ? trim((string) $validated['q']) : null,
            null,
            $periodStart,
            null,
            (int) $validated['grade_level_id'],
        )->afterResponse();

        return response()->json([
            'id' => $exportId,
            'status' => 'queued',
            'message' => '已在背景產生繳費條，完成後可下載。',
        ]);
    }

    public function rosterNoticeExportStatus(Request $request, string $export): JsonResponse
    {
        $state = Cache::get(PaymentNoticeExport::cacheKey($export));
        if (! is_array($state) || (int) ($state['user_id'] ?? 0) !== (int) $request->user()->id) {
            abort(404, '找不到此匯出任務。');
        }

        return response()->json([
            'id' => $export,
            'status' => $state['status'] ?? 'unknown',
            'message' => $state['message'] ?? null,
            'count' => $state['count'] ?? null,
            'download_url' => ($state['status'] ?? '') === 'ready'
                ? route('payment-lists.notices-export.download', ['export' => $export])
                : null,
        ]);
    }

    public function downloadRosterNoticeExport(Request $request, string $export): StreamedResponse
    {
        $state = Cache::get(PaymentNoticeExport::cacheKey($export));
        if (! is_array($state) || (int) ($state['user_id'] ?? 0) !== (int) $request->user()->id) {
            abort(404, '找不到此匯出任務。');
        }
        if (($state['status'] ?? '') !== 'ready') {
            abort(409, 'PDF 尚未完成。');
        }

        $path = (string) ($state['path'] ?? '');
        if ($path === '' || ! Storage::disk('local')->exists($path)) {
            abort(404, '檔案不存在或已過期。');
        }

        $filename = (string) ($state['filename'] ?? 'payment-notices.pdf');

        return Storage::disk('local')->download($path, $filename, [
            'Content-Type' => 'application/pdf',
        ]);
    }

    /**
     * 依年級收費設定列出可選帳期起始月（自訂期別／按季），不列出全部月份。
     *
     * @return list<array{value:string, label:string}>
     */
    private function rosterPeriodMonthOptions(?int $gradeLevelId): array
    {
        if ($gradeLevelId === null) {
            return [];
        }

        $plans = FeePlan::query()
            ->with('periods')
            ->where('is_active', true)
            ->where(function ($query) use ($gradeLevelId): void {
                $query->where('grade_level_id', $gradeLevelId)
                    ->orWhereNull('grade_level_id');
            })
            ->get();

        /** @var array<int, string> $monthLabels 起始月 → 期別標籤 */
        $monthLabels = [];

        foreach ($plans as $plan) {
            if ($plan->unit === 'custom_period') {
                foreach ($plan->periods as $period) {
                    $start = (int) $period->start_month;
                    if ($start < 1 || $start > 12) {
                        continue;
                    }
                    $monthLabels[$start] = $period->label();
                }

                continue;
            }

            if ($plan->unit === 'session_block') {
                $size = max(1, (int) ($plan->session_block_size ?? 3));
                $month = 7;
                for ($i = 0; $i < 12; $i++) {
                    $end = (($month - 1 + $size - 1) % 12) + 1;
                    $monthLabels[$month] = $month === $end
                        ? $month.'月'
                        : $month.'–'.$end.'月';
                    $month = (($month - 1 + $size) % 12) + 1;
                    if ($month === 7) {
                        break;
                    }
                }
            }
        }

        if ($monthLabels === []) {
            return [];
        }

        // 學年順序：7 月起
        $ordered = [];
        foreach ([7, 8, 9, 10, 11, 12, 1, 2, 3, 4, 5, 6] as $month) {
            if (isset($monthLabels[$month])) {
                $ordered[$month] = $monthLabels[$month];
            }
        }

        $nowKey = ((int) now()->format('Y')) * 12 + (int) now()->format('n');
        $minKey = $nowKey - 2;
        $maxKey = $nowKey + 14;
        $options = [];

        for ($key = $minKey; $key <= $maxKey; $key++) {
            $year = intdiv($key - 1, 12);
            $month = (($key - 1) % 12) + 1;
            if (! isset($ordered[$month])) {
                continue;
            }
            $options[] = [
                'value' => sprintf('%04d-%02d', $year, $month),
                'label' => sprintf('%d/%d 起（%s）', $year, $month, $ordered[$month]),
            ];
        }

        return $options;
    }

    /**
     * 依年級分組繳費名單（列印每年級一張；含尚無待繳的年級空表）。
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array{grade_name:string, rows:list<array<string, mixed>>}>
     */
    private function groupRosterRowsByGrade(array $rows): array
    {
        $gradeNames = GradeLevel::query()
            ->orderBy('sort_order')
            ->orderBy('code')
            ->pluck('name')
            ->map(fn ($name) => (string) $name)
            ->values()
            ->all();

        $grouped = [];
        foreach ($gradeNames as $name) {
            $grouped[$name] = [];
        }

        $ungraded = [];
        foreach ($rows as $row) {
            $name = trim((string) ($row['grade_name'] ?? ''));
            if ($name === '' || ! array_key_exists($name, $grouped)) {
                $ungraded[] = $row;

                continue;
            }
            $grouped[$name][] = $row;
        }

        $sheets = [];
        foreach ($grouped as $gradeName => $gradeRows) {
            $sheets[] = [
                'grade_name' => $gradeName,
                'rows' => array_values($gradeRows),
            ];
        }

        if ($ungraded !== []) {
            $sheets[] = [
                'grade_name' => '未分年級',
                'rows' => array_values($ungraded),
            ];
        }

        return $sheets;
    }

    /** 新增收款／報名計價 */
    public function create(Request $request): Response|RedirectResponse
    {
        $validated = $request->validate([
            'student_id' => ['nullable', 'integer', 'exists:students,id'],
            'course_ids' => ['nullable', 'array'],
            'course_ids.*' => ['integer', 'exists:courses,id'],
            'pay_cycle' => ['nullable', 'string', 'in:monthly,quarterly,annual'],
            'as_of' => ['nullable', 'date'],
            'start_date' => ['nullable', 'date'],
            'embed' => ['nullable', 'boolean'],
            'saved' => ['nullable', 'boolean'],
            'edit_from' => ['nullable', 'regex:/^\d{4}-\d{1,2}$/', 'required_with:edit_to'],
            'edit_to' => ['nullable', 'regex:/^\d{4}-\d{1,2}$/', 'required_with:edit_from'],
            'grade_level_id' => ['nullable', 'integer', 'exists:grade_levels,id'],
            'return_grade' => ['nullable', 'integer', 'exists:grade_levels,id'],
            'roster_fee' => ['nullable', 'integer', 'min:0'],
            'roster_start_year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'roster_start_month' => ['nullable', 'integer', 'min:1', 'max:12'],
            'roster_edit' => ['nullable', 'boolean'],
        ]);
        $embed = $request->boolean('embed');
        $rosterEdit = $request->boolean('roster_edit');

        $studentPayload = null;
        $edit = null;
        $gradeFilter = isset($validated['grade_level_id']) ? (int) $validated['grade_level_id'] : null;
        $gradeStudents = [];
        if (empty($validated['student_id']) && $gradeFilter !== null) {
            $gradeStudents = $this->studentsForGrade($gradeFilter);
        }
        $subjects = [];
        $warnings = [];
        $hasPriorPayments = false;
        $suggestedStartDate = null;
        $suggestedCourseIds = [];
        $suggestedPayCycle = 'quarterly';
        $suggestedCourseMonths = null;
        $enrolledCourseIds = [];
        $bundles = [];
        $rosterAllowance = 0;
        $rosterFeeDiscountId = null;

        if (! empty($validated['student_id'])) {
            $student = Student::query()->findOrFail((int) $validated['student_id']);
            $this->authorizeTeacherCanViewStudent($student);
            $student->load(['gradeLevel:id,name,code', 'academicYear:id,year_code,name']);
            $subjects = EnrollmentPricing::subjectsForStudent($student);
            $bundles = EnrollmentPricing::bundlesForStudent($student);
            $warnings = $this->warnings($student, $subjects);
            $studentPayload = [
                'id' => $student->id,
                'student_code' => $student->student_code,
                'name' => $student->name,
                'grade_name' => $student->gradeLevel?->name,
                'grade_code' => $student->gradeLevel?->code !== null ? (int) $student->gradeLevel->code : null,
                'grade_level_id' => $student->grade_level_id !== null ? (int) $student->grade_level_id : null,
                'academic_year_name' => $student->academicYear?->name,
            ];
            $hasPriorPayments = BillingRenewal::hasPriorPayments($student);
            $suggestedStartDate = ! empty($validated['start_date'])
                ? (string) $validated['start_date']
                : BillingRenewal::suggestedStartDate($student);
            $enrolledCourseIds = PromotionCourses::intendedOrSnapshotCourseIds($student);

            $subjectIdSet = collect($subjects)->pluck('id')->map(fn ($id) => (int) $id)->all();
            $requestCourseIds = array_values(array_unique(array_map(
                'intval',
                $validated['course_ids'] ?? []
            )));
            $requestCourseIds = array_values(array_filter(
                $requestCourseIds,
                fn (int $id) => in_array($id, $subjectIdSet, true)
            ));

            if ($requestCourseIds !== []) {
                $suggestedCourseIds = $requestCourseIds;
            } else {
                $intended = PromotionCourses::intendedOrSnapshotCourseIds($student);
                $suggestedCourseIds = array_values(array_filter(
                    $intended,
                    fn (int $id) => in_array($id, $subjectIdSet, true)
                ));
                $snapshot = BillingRenewal::lastPaidRenewalSnapshot($student);
                if ($snapshot !== null) {
                    $suggestedPayCycle = $snapshot['pay_cycle'];
                }
            }

            if (! empty($validated['pay_cycle'])) {
                $suggestedPayCycle = $validated['pay_cycle'];
            }

            if (! empty($validated['edit_from']) && ! empty($validated['edit_to'])) {
                $edit = $this->editContext($student, $validated['edit_from'], $validated['edit_to']);
                if ($edit !== null) {
                    $suggestedCourseIds = array_values(array_filter(
                        $edit['course_ids'],
                        fn (int $id) => in_array($id, $subjectIdSet, true)
                    ));
                    $suggestedPayCycle = $edit['pay_cycle'];
                    $suggestedStartDate = $edit['start_date'];
                    $suggestedCourseMonths = $edit['course_months'];
                    $hasPriorPayments = true;
                }
            }

            if ($edit === null && $suggestedStartDate !== null && $suggestedCourseIds !== []) {
                $plan = BillingRenewal::perCourseNextPeriod(
                    $student,
                    $suggestedCourseIds,
                    $suggestedStartDate,
                    $suggestedPayCycle,
                );
                if ($plan['split']) {
                    $suggestedCourseMonths = $plan['course_months'];
                    $suggestedStartDate = $plan['start_date'];
                }
            }

            // 從名單進來（編輯或確認收款）：若已有覆寫，帶入科目／月份／金額／折讓
            if (
                isset($validated['roster_start_year'], $validated['roster_start_month'])
                && Schema::hasTable('payment_roster_overrides')
            ) {
                $existingOverride = PaymentRosterOverride::query()
                    ->where('student_id', $student->id)
                    ->where('start_year', (int) $validated['roster_start_year'])
                    ->where('start_month', (int) $validated['roster_start_month'])
                    ->first();
                if ($existingOverride !== null) {
                    if (is_array($existingOverride->course_ids) && $existingOverride->course_ids !== []) {
                        $suggestedCourseIds = array_values(array_filter(
                            array_map('intval', $existingOverride->course_ids),
                            fn (int $id) => in_array($id, $subjectIdSet, true)
                        ));
                    }
                    if (is_array($existingOverride->course_months) && $existingOverride->course_months !== []) {
                        $suggestedCourseMonths = [];
                        foreach ($existingOverride->course_months as $cid => $keys) {
                            $suggestedCourseMonths[(int) $cid] = array_values(array_map('strval', (array) $keys));
                        }
                    }
                    if (is_string($existingOverride->pay_cycle) && $existingOverride->pay_cycle !== '') {
                        $suggestedPayCycle = $existingOverride->pay_cycle;
                    }
                    if ($existingOverride->fee !== null && empty($validated['roster_fee'])) {
                        $validated['roster_fee'] = (int) $existingOverride->fee;
                    }
                    $rosterAllowance = max(0, (int) ($existingOverride->allowance ?? 0));
                    $rosterFeeDiscountId = $existingOverride->fee_discount_id !== null
                        ? (int) $existingOverride->fee_discount_id
                        : null;
                }
            }
        }

        $materialStatus = [];
        if (! empty($validated['student_id'] ?? null) && isset($student)) {
            $asOf = $validated['as_of']
                ?? $suggestedStartDate
                ?? Carbon::today()->toDateString();
            $subjectsById = collect($subjects)->keyBy('id')->all();
            $statusCourseIds = $suggestedCourseIds !== []
                ? $suggestedCourseIds
                : collect($subjects)->pluck('id')->map(fn ($id) => (int) $id)->all();
            $materialStatus = MaterialHalfYear::statusForCourses(
                $student,
                $statusCourseIds,
                $asOf,
                $subjectsById
            );
            if ($edit !== null) {
                $materialStatus = $this->releaseEditedMaterial($materialStatus, $edit['material_halves']);
            }
        }

        return Inertia::render('StudentPayments/Create', [
            'edit' => $edit,
            'embed' => $embed,
            'embed_saved' => $request->boolean('saved'),
            'grade_levels' => GradeLevel::query()
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('code')
                ->get(['id', 'name'])
                ->map(fn (GradeLevel $g): array => ['id' => $g->id, 'name' => $g->name])
                ->all(),
            'grade_filter' => $gradeFilter,
            'grade_students' => $gradeStudents,
            'return_grade_level_id' => isset($validated['return_grade']) ? (int) $validated['return_grade'] : null,
            'student' => $studentPayload,
            'subjects' => $subjects,
            'warnings' => $warnings,
            'has_prior_payments' => $hasPriorPayments,
            'suggested_start_date' => $suggestedStartDate,
            'suggested_course_ids' => $suggestedCourseIds,
            'suggested_pay_cycle' => $suggestedPayCycle,
            'suggested_course_months' => $suggestedCourseMonths,
            'enrolled_course_ids' => $enrolledCourseIds,
            'roster_fee' => isset($validated['roster_fee'])
                ? (int) $validated['roster_fee']
                : null,
            'roster_allowance' => $rosterAllowance,
            'roster_fee_discount_id' => $rosterFeeDiscountId,
            'roster_period' => isset($validated['roster_start_year'], $validated['roster_start_month'])
                ? [
                    'start_year' => (int) $validated['roster_start_year'],
                    'start_month' => (int) $validated['roster_start_month'],
                ]
                : null,
            'roster_edit' => $rosterEdit,
            'bundles' => $bundles,
            'material_status' => $materialStatus,
            'fee_discounts' => isset($student)
                ? FeeDiscount::query()
                    ->active()
                    ->availableOn(Carbon::today()->toDateString())
                    ->forGrade($student->grade_level_id !== null ? (int) $student->grade_level_id : null)
                    ->orderBy('sort_order')
                    ->orderBy('name')
                    ->get()
                    ->map(fn (FeeDiscount $row): array => [
                        'id' => $row->id,
                        'name' => $row->name,
                        'type' => $row->type,
                        'value' => (int) $row->value,
                        'label' => $row->label(),
                        'grade_level_id' => $row->grade_level_id !== null
                            ? (int) $row->grade_level_id
                            : null,
                    ])
                    ->values()
                    ->all()
                : [],
            'grade9_package' => isset($student)
                ? Grade9AnnualPackage::metaForStudent($student)
                : null,
            'annual_intent' => isset($student)
                ? (($intent = $student->plannedAnnualIntent()) !== null
                    ? $intent->toPayload()
                    : null)
                : null,
        ]);
    }

    public function search(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:255'],
        ]);
        $q = trim((string) ($validated['q'] ?? ''));
        if ($q === '') {
            return response()->json(['students' => []]);
        }

        $query = Student::query()
            ->with(['gradeLevel:id,name'])
            ->where(function ($builder) use ($q): void {
                $builder->where('name', 'like', '%'.$q.'%')
                    ->orWhere('student_code', 'like', '%'.$q.'%');
            })
            ->orderBy('name')
            ->limit(20);

        $user = auth()->user();
        if ($user?->role === User::ROLE_TEACHER) {
            $teacherId = $user->teacher?->id;
            if ($teacherId === null) {
                return response()->json(['students' => []]);
            }
            $query->whereHas('enrollments.classroom', fn ($builder) => $builder->where('teacher_id', $teacherId));
        }

        $students = $query->get(['id', 'student_code', 'name', 'grade_level_id', 'status'])
            ->map(fn (Student $student): array => [
                'id' => $student->id,
                'student_code' => $student->student_code,
                'name' => $student->name,
                'grade_name' => $student->gradeLevel?->name,
                'status' => $student->status,
            ])
            ->values()
            ->all();

        return response()->json(['students' => $students]);
    }

    /** 收款明細 */
    public function show(Request $request, Student $student): Response
    {
        $validated = $request->validate([
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100', 'required_with:month'],
            'month' => ['nullable', 'integer', 'min:1', 'max:12', 'required_with:year'],
            'from_year' => ['nullable', 'integer', 'min:2000', 'max:2100', 'required_with:from_month'],
            'from_month' => ['nullable', 'integer', 'min:1', 'max:12', 'required_with:from_year'],
            'to_year' => ['nullable', 'integer', 'min:2000', 'max:2100', 'required_with:to_month'],
            'to_month' => ['nullable', 'integer', 'min:1', 'max:12', 'required_with:to_year'],
        ]);

        $this->authorizeTeacherCanViewStudent($student);
        $student->load(['gradeLevel:id,name', 'academicYear:id,year_code,name']);

        $year = isset($validated['year']) ? (int) $validated['year'] : null;
        $month = isset($validated['month']) ? (int) $validated['month'] : null;
        $fromYear = isset($validated['from_year']) ? (int) $validated['from_year'] : null;
        $fromMonth = isset($validated['from_month']) ? (int) $validated['from_month'] : null;
        $toYear = isset($validated['to_year']) ? (int) $validated['to_year'] : null;
        $toMonth = isset($validated['to_month']) ? (int) $validated['to_month'] : null;

        if ($fromYear === null && $year !== null && $month !== null) {
            $fromYear = $year;
            $fromMonth = $month;
            $toYear = $year;
            $toMonth = $month;
        }

        $baseQuery = Reconciliation::query()
            ->where('student_id', $student->id);

        if ($fromYear !== null && $fromMonth !== null && $toYear !== null && $toMonth !== null) {
            $startKey = $fromYear * 12 + $fromMonth;
            $endKey = $toYear * 12 + $toMonth;
            $baseQuery->whereRaw('(billing_year * 12 + billing_month) between ? and ?', [$startKey, $endKey]);
        }

        $rows = (clone $baseQuery)
            ->with([
                'classroom.course.courseCategory',
                'course.courseCategory',
                'settledByUser:id,name',
            ])
            ->orderByDesc('billing_year')
            ->orderByDesc('billing_month')
            ->orderByDesc('id')
            ->paginate(50)
            ->through(fn (Reconciliation $row): array => [
                'id' => $row->id,
                'billing_year' => $row->billing_year,
                'billing_month' => $row->billing_month,
                'classroom_name' => $row->classroom?->name ?? '—',
                'course_name' => $row->course?->name ?? $row->classroom?->course?->name ?? '—',
                'course_category_name' => $row->course?->courseCategory?->name
                    ?? $row->classroom?->course?->courseCategory?->name
                    ?? '—',
                'expected_amount' => (int) $row->expected_amount,
                'paid_amount' => (int) $row->paid_amount,
                'paid_date' => $row->paid_date?->toDateString(),
                'status' => $row->status,
                'settled_by_name' => $row->settledByUser?->name ?? '—',
                'note' => $row->note,
                'pay_cycle' => $row->pay_cycle,
                'receipt_no' => $row->receipt_no,
            ]);

        $unpaidTotal = (int) (clone $baseQuery)
            ->where('status', 'unpaid')
            ->sum('expected_amount');
        $paidTotal = (int) (clone $baseQuery)
            ->where('status', 'paid')
            ->sum('paid_amount');

        $period = null;
        if ($fromYear !== null && $fromMonth !== null && $toYear !== null && $toMonth !== null) {
            $periodRows = (clone $baseQuery)->get([
                'course_id',
                'expected_amount',
                'paid_amount',
                'paid_date',
                'status',
                'settled_by_user_id',
                'receipt_no',
            ]);
            $latestPaid = (clone $baseQuery)
                ->whereNotNull('paid_date')
                ->with('settledByUser:id,name')
                ->orderByDesc('paid_date')
                ->orderByDesc('id')
                ->first();

            $periodLabel = ($fromYear === $toYear && $fromMonth === $toMonth)
                ? sprintf('%d/%d', $fromYear, $fromMonth)
                : sprintf('%d/%d — %d/%d', $fromYear, $fromMonth, $toYear, $toMonth);

            $receiptNos = $periodRows
                ->pluck('receipt_no')
                ->filter(fn ($no) => is_string($no) && $no !== '')
                ->unique()
                ->values()
                ->all();

            $period = [
                'start_year' => $fromYear,
                'start_month' => $fromMonth,
                'end_year' => $toYear,
                'end_month' => $toMonth,
                'billing_year' => $toYear,
                'billing_month' => $toMonth,
                'period_label' => $periodLabel,
                'expected_total' => (int) $periodRows->sum('expected_amount'),
                'paid_total' => (int) $periodRows->sum('paid_amount'),
                'course_count' => $periodRows->pluck('course_id')->filter()->unique()->count(),
                'status' => $this->groupStatus($periodRows->pluck('status')->all()),
                'paid_date' => $latestPaid?->paid_date?->toDateString(),
                'settled_by_name' => $latestPaid?->settledByUser?->name ?? '—',
                'receipt_no' => $receiptNos[0] ?? $latestPaid?->receipt_no,
                'receipt_nos' => $receiptNos,
            ];
        }

        return Inertia::render('StudentPayments/Detail', [
            'student' => [
                'id' => $student->id,
                'student_code' => $student->student_code,
                'name' => $student->name,
                'grade_name' => $student->gradeLevel?->name,
                'academic_year_name' => $student->academicYear?->name,
            ],
            'rows' => $rows,
            'summary' => [
                'unpaid_total' => $unpaidTotal,
                'paid_total' => $paidTotal,
            ],
            'period' => $period,
            'renewal' => BillingRenewal::renewalSummary($student),
        ]);
    }

    /**
     * 新增收款：依年級列出學生（不含已畢業），附最近已繳帳期月。
     *
     * @return list<array{id:int, student_code:?string, name:string, status:string, paid_through:?string}>
     */
    private function studentsForGrade(int $gradeLevelId): array
    {
        $query = Student::query()
            ->where('grade_level_id', $gradeLevelId)
            ->where('status', '!=', 'graduated')
            ->orderBy('student_code')
            ->orderBy('name');

        $user = auth()->user();
        if ($user?->role === User::ROLE_TEACHER) {
            $teacherId = $user->teacher?->id;
            if ($teacherId === null) {
                return [];
            }
            $query->whereHas('enrollments.classroom', fn ($builder) => $builder->where('teacher_id', $teacherId));
        }

        $students = $query->get(['id', 'student_code', 'name', 'status']);

        $latestKeys = Reconciliation::query()
            ->whereIn('student_id', $students->pluck('id'))
            ->where('status', '!=', 'cancelled')
            ->groupBy('student_id')
            ->selectRaw('student_id, MAX(billing_year * 12 + billing_month) as end_key')
            ->pluck('end_key', 'student_id');

        return $students
            ->map(function (Student $student) use ($latestKeys): array {
                $endKey = isset($latestKeys[$student->id]) ? (int) $latestKeys[$student->id] : null;

                return [
                    'id' => $student->id,
                    'student_code' => $student->student_code,
                    'name' => $student->name,
                    'status' => (string) $student->status,
                    'paid_through' => $endKey !== null
                        ? sprintf('%d/%d', intdiv($endKey - 1, 12), (($endKey - 1) % 12) + 1)
                        : null,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * 已繳帳期：僅調整收據／收款日（金額鎖定，不受後續收費設定變動影響）。
     */
    public function editPeriodMeta(Request $request, Student $student): Response|RedirectResponse
    {
        $this->authorizeTeacherCanViewStudent($student);

        $validated = $request->validate([
            'from' => ['required', 'regex:/^\d{4}-\d{1,2}$/'],
            'to' => ['required', 'regex:/^\d{4}-\d{1,2}$/'],
        ]);

        $edit = $this->editContext($student, $validated['from'], $validated['to']);
        if ($edit === null) {
            return redirect()
                ->route('student-payments.index')
                ->withErrors(['edit' => '找不到該帳期收款，可能已被刪除。']);
        }

        $student->load(['gradeLevel:id,name']);
        $courseNames = Course::query()
            ->whereIn('id', $edit['course_ids'])
            ->orderBy('name')
            ->pluck('name')
            ->values()
            ->all();

        $expectedTotal = (int) Reconciliation::query()
            ->whereIn('id', $edit['reconciliation_ids'])
            ->sum('expected_amount');

        return Inertia::render('StudentPayments/EditPeriodMeta', [
            'student' => [
                'id' => $student->id,
                'student_code' => $student->student_code,
                'name' => $student->name,
                'grade_name' => $student->gradeLevel?->name,
            ],
            'period' => [
                'from' => $edit['from'],
                'to' => $edit['to'],
                'period_label' => $edit['period_label'],
                'pay_cycle' => $edit['pay_cycle'],
                'course_names' => $courseNames,
                'expected_total' => $expectedTotal,
                'receipt_no' => $edit['receipt_no'],
                'paid_date' => $edit['paid_date'],
            ],
        ]);
    }

    /** 更新已繳帳期之收據／收款日（不改金額） */
    public function updatePeriodMeta(Request $request, Student $student): RedirectResponse
    {
        $this->authorizeTeacherCanViewStudent($student);

        $validated = $request->validate([
            'from' => ['required', 'regex:/^\d{4}-\d{1,2}$/'],
            'to' => ['required', 'regex:/^\d{4}-\d{1,2}$/'],
            'receipt_no' => ['nullable', 'string', 'max:20'],
            'paid_date' => ['nullable', 'date'],
        ]);

        $edit = $this->editContext($student, $validated['from'], $validated['to']);
        if ($edit === null) {
            return back()->withErrors(['from' => '找不到該帳期收款，可能已被刪除。']);
        }

        $receiptNo = isset($validated['receipt_no'])
            ? trim((string) $validated['receipt_no'])
            : '';
        $receiptNo = $receiptNo === '' ? null : $receiptNo;
        $paidDate = $validated['paid_date'] ?? null;

        $amountBefore = (int) Reconciliation::query()
            ->whereIn('id', $edit['reconciliation_ids'])
            ->sum('expected_amount');

        Reconciliation::query()
            ->whereIn('id', $edit['reconciliation_ids'])
            ->update([
                'receipt_no' => $receiptNo,
                'paid_date' => $paidDate,
            ]);

        $amountAfter = (int) Reconciliation::query()
            ->whereIn('id', $edit['reconciliation_ids'])
            ->sum('expected_amount');

        if ($amountBefore !== $amountAfter) {
            // 防衛：金額絕不可被此路徑改動
            return back()->withErrors(['from' => '更新失敗：金額異常變動，已中止。']);
        }

        // 列表漂浮視窗／原頁面皆用 back，方便留在原畫面
        return back()->with('success', '已更新收據／收款日（金額未變動）。');
    }

    /** 刪除整期收款（含本期所收教材紀錄） */
    public function destroyPeriod(Request $request, Student $student): RedirectResponse
    {
        $this->authorizeTeacherCanViewStudent($student);

        $validated = $request->validate([
            'from' => ['required', 'regex:/^\d{4}-\d{1,2}$/'],
            'to' => ['required', 'regex:/^\d{4}-\d{1,2}$/'],
        ]);

        [$fromYear, $fromMonth] = array_map('intval', explode('-', $validated['from']));
        [$toYear, $toMonth] = array_map('intval', explode('-', $validated['to']));
        $startKey = $fromYear * 12 + $fromMonth;
        $endKey = $toYear * 12 + $toMonth;

        $edit = $this->editContext($student, $validated['from'], $validated['to']);
        $materialIds = $edit['material_payment_ids'] ?? [];

        $deleted = DB::transaction(function () use ($student, $startKey, $endKey, $materialIds): int {
            if ($materialIds !== []) {
                StudentMaterialPayment::query()->whereIn('id', $materialIds)->delete();
            }

            return Reconciliation::query()
                ->where('student_id', $student->id)
                ->whereRaw('(billing_year * 12 + billing_month) between ? and ?', [$startKey, $endKey])
                ->delete();
        });

        if ($deleted === 0) {
            return back()->withErrors(['delete' => '找不到要刪除的帳期，可能已被刪除。']);
        }

        $label = $startKey === $endKey
            ? sprintf('%d/%d', $fromYear, $fromMonth)
            : sprintf('%d/%d — %d/%d', $fromYear, $fromMonth, $toYear, $toMonth);

        return back()->with('success', sprintf('已刪除 %s %s 的收款（%d 筆月份紀錄）。', $student->name, $label, $deleted));
    }

    /**
     * 編輯既有帳期：以「新增收款」畫面重新試算，存檔時整期取代。
     * 教材半年紀錄未綁定帳期，以「本期科目＋收取日落在本期月份內」認定為同一次收款。
     *
     * @return array{
     *   from:string,
     *   to:string,
     *   period_label:string,
     *   course_ids:list<int>,
     *   pay_cycle:string,
     *   start_date:string,
     *   month_keys:list<string>,
     *   course_months:array<int, list<string>>,
     *   receipt_no:?string,
     *   fee_discount_id:?int,
     *   allowance:int,
     *   paid_date:?string,
     *   settled_by_user_id:?int,
     *   material_halves:list<array{course_id:int, period_year:int, period_half:string, amount:int}>,
     *   reconciliation_ids:list<int>,
     *   material_payment_ids:list<int>
     * }|null
     */
    private function editContext(Student $student, string $from, string $to): ?array
    {
        [$fromYear, $fromMonth] = array_map('intval', explode('-', $from));
        [$toYear, $toMonth] = array_map('intval', explode('-', $to));
        if ($fromMonth < 1 || $fromMonth > 12 || $toMonth < 1 || $toMonth > 12) {
            return null;
        }
        $startKey = $fromYear * 12 + $fromMonth;
        $endKey = $toYear * 12 + $toMonth;
        if ($startKey > $endKey) {
            return null;
        }

        $rows = Reconciliation::query()
            ->where('student_id', $student->id)
            ->where('status', '!=', 'cancelled')
            ->whereRaw('(billing_year * 12 + billing_month) between ? and ?', [$startKey, $endKey])
            ->orderBy('billing_year')
            ->orderBy('billing_month')
            ->orderBy('id')
            ->get();

        if ($rows->isEmpty()) {
            return null;
        }

        $courseIds = $rows->pluck('course_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();

        $payCycle = $rows->pluck('pay_cycle')
            ->first(fn ($cycle) => in_array($cycle, ['monthly', 'quarterly', 'annual'], true))
            ?? 'quarterly';

        $allowance = 0;
        foreach ($rows as $row) {
            if (is_string($row->note) && preg_match('/折讓 ([\d,]+)/u', $row->note, $m)) {
                $allowance += (int) str_replace(',', '', $m[1]);
            }
        }

        $firstPaid = $rows->first(fn (Reconciliation $row) => $row->paid_date !== null);

        $periodStart = Carbon::create($fromYear, $fromMonth, 1)->startOfMonth();
        $periodEnd = Carbon::create($toYear, $toMonth, 1)->endOfMonth();
        $materialRows = StudentMaterialPayment::query()
            ->where('student_id', $student->id)
            ->whereIn('course_id', $courseIds)
            ->whereBetween('paid_at', [$periodStart->toDateString(), $periodEnd->toDateString()])
            ->get(['id', 'course_id', 'period_year', 'period_half', 'amount']);

        return [
            'from' => $fromYear.'-'.$fromMonth,
            'to' => $toYear.'-'.$toMonth,
            'period_label' => $startKey === $endKey
                ? sprintf('%d/%d', $fromYear, $fromMonth)
                : sprintf('%d/%d — %d/%d', $fromYear, $fromMonth, $toYear, $toMonth),
            'course_ids' => $courseIds,
            'pay_cycle' => $payCycle,
            'start_date' => $periodStart->toDateString(),
            'month_keys' => $rows
                ->map(fn (Reconciliation $row): string => $row->billing_year.'-'.$row->billing_month)
                ->unique()
                ->values()
                ->all(),
            'course_months' => $rows
                ->filter(fn (Reconciliation $row) => $row->course_id !== null)
                ->groupBy('course_id')
                ->map(fn ($group) => $group
                    ->map(fn (Reconciliation $row): string => $row->billing_year.'-'.$row->billing_month)
                    ->unique()
                    ->values()
                    ->all())
                ->all(),
            'receipt_no' => $rows->pluck('receipt_no')->first(fn ($no) => is_string($no) && $no !== ''),
            'fee_discount_id' => ($id = $rows->pluck('fee_discount_id')->first(fn ($v) => $v !== null)) !== null
                ? (int) $id
                : null,
            'allowance' => $allowance,
            'paid_date' => $firstPaid?->paid_date?->toDateString(),
            'settled_by_user_id' => $firstPaid?->settled_by_user_id !== null
                ? (int) $firstPaid->settled_by_user_id
                : null,
            'material_halves' => $materialRows
                ->map(fn (StudentMaterialPayment $row): array => [
                    'course_id' => (int) $row->course_id,
                    'period_year' => (int) $row->period_year,
                    'period_half' => (string) $row->period_half,
                    'amount' => (int) $row->amount,
                ])
                ->values()
                ->all(),
            'reconciliation_ids' => $rows->pluck('id')->map(fn ($id) => (int) $id)->all(),
            'material_payment_ids' => $materialRows->pluck('id')->map(fn ($id) => (int) $id)->all(),
        ];
    }

    /**
     * 編輯中的帳期所收的教材，在狀態上視為可重新勾選，並帶入原金額。
     *
     * @param  list<array<string, mixed>>  $status
     * @param  list<array{course_id:int, period_year:int, period_half:string, amount:int}>  $released
     * @return list<array<string, mixed>>
     */
    private function releaseEditedMaterial(array $status, array $released): array
    {
        $map = [];
        foreach ($released as $row) {
            $map[$row['course_id'].'-'.$row['period_year'].'-'.$row['period_half']] = $row;
        }

        return array_map(function (array $row) use ($map): array {
            $key = $row['course_id'].'-'.$row['period_year'].'-'.$row['period_half'];
            if (! isset($map[$key])) {
                return $row;
            }

            return array_merge($row, [
                'can_charge' => true,
                'amount' => $map[$key]['amount'],
                'paid_at' => null,
                'note' => null,
            ]);
        }, $status);
    }

    /** 報名計價（導回首頁並帶入學生） */
    public function quote(Student $student): RedirectResponse
    {
        $this->authorizeTeacherCanViewStudent($student);

        return redirect()->route('student-payments.create', ['student_id' => $student->id]);
    }

    public function store(Request $request, Student $student): RedirectResponse
    {
        $this->authorizeTeacherCanViewStudent($student);

        $validated = $request->validate([
            'course_ids' => ['required', 'array', 'min:1'],
            'course_ids.*' => ['integer', 'exists:courses,id'],
            'pay_cycle' => ['required', 'in:monthly,quarterly,annual'],
            'sessions' => ['nullable', 'array'],
            'sessions.*.date' => ['required', 'date'],
            'sessions.*.course_id' => ['required', 'integer', 'exists:courses,id'],
            'allowance' => ['nullable', 'integer', 'min:0'],
            'start_date' => ['nullable', 'date'],
            'charge_material_course_ids' => ['nullable', 'array'],
            'charge_material_course_ids.*' => ['integer', 'exists:courses,id'],
            'material_half_charges' => ['nullable', 'array'],
            'material_half_charges.*.course_id' => ['required', 'integer', 'exists:courses,id'],
            'material_half_charges.*.period_year' => ['required', 'integer', 'between:2000,2100'],
            'material_half_charges.*.period_half' => ['required', 'in:H1,H2'],
            'material_half_charges.*.amount' => ['required', 'integer', 'min:1'],
            'fee_discount_id' => ['nullable', 'integer', 'exists:fee_discounts,id'],
            'receipt_no' => ['nullable', 'string', 'max:20'],
            'edit_from' => ['nullable', 'regex:/^\d{4}-\d{1,2}$/', 'required_with:edit_to'],
            'edit_to' => ['nullable', 'regex:/^\d{4}-\d{1,2}$/', 'required_with:edit_from'],
            'return_grade_level_id' => ['nullable', 'integer', 'exists:grade_levels,id'],
            'embed' => ['nullable', 'boolean'],
            'course_months' => ['nullable', 'array'],
            'course_months.*' => ['array', 'min:1'],
            'course_months.*.*' => ['string', 'regex:/^\d{4}-\d{1,2}$/'],
        ]);
        $embed = $request->boolean('embed');

        $edit = null;
        if (! empty($validated['edit_from']) && ! empty($validated['edit_to'])) {
            $edit = $this->editContext($student, $validated['edit_from'], $validated['edit_to']);
            if ($edit === null) {
                return back()->withErrors([
                    'edit' => '找不到要編輯的帳期，可能已被刪除。',
                ]);
            }
        }

        /** @var array<int, list<string>>|null $courseMonths */
        $courseMonths = null;
        if (! empty($validated['course_months'])) {
            $courseMonths = [];
            foreach ($validated['course_months'] as $cid => $keys) {
                $courseMonths[(int) $cid] = array_values(array_unique($keys));
            }
        }

        $startDate = $validated['start_date'] ?? null;
        if ($startDate === null && $edit === null) {
            $startDate = BillingRenewal::suggestedStartDate($student);
        }

        $courseIdSet = array_fill_keys(array_map('intval', $validated['course_ids']), true);

        $chargeMaterialCourseIds = array_values(array_unique(array_map(
            'intval',
            $validated['charge_material_course_ids'] ?? []
        )));
        $chargeMaterialCourseIds = array_values(array_filter(
            $chargeMaterialCourseIds,
            fn (int $id) => isset($courseIdSet[$id])
        ));

        /** @var list<array{course_id:int, period_year:int, period_half:string, amount:int}> $materialHalfCharges */
        $materialHalfCharges = [];
        foreach ($validated['material_half_charges'] ?? [] as $row) {
            $cid = (int) ($row['course_id'] ?? 0);
            if (! isset($courseIdSet[$cid])) {
                continue;
            }
            $periodYear = (int) $row['period_year'];
            $periodHalf = (string) $row['period_half'];
            $gateMonth = $periodHalf === 'H1' ? 1 : 7;
            // 僅帳期含 1 月（上半年）或 7 月（下半年）才收；其他月份略過
            $monthKeys = $courseMonths[$cid] ?? [];
            $hasGate = false;
            foreach ($monthKeys as $key) {
                [$y, $m] = array_map('intval', explode('-', (string) $key));
                if ($y === $periodYear && $m === $gateMonth) {
                    $hasGate = true;
                    break;
                }
            }
            if ($monthKeys !== [] && ! $hasGate) {
                continue;
            }
            $materialHalfCharges[] = [
                'course_id' => $cid,
                'period_year' => $periodYear,
                'period_half' => $periodHalf,
                'amount' => (int) $row['amount'],
            ];
        }

        $grade9Package = Grade9AnnualPackage::matchPackage(
            $student,
            $validated['course_ids'],
            $validated['pay_cycle'],
            $startDate,
        );
        $useGrade9Package = $grade9Package !== null;

        if ($useGrade9Package) {
            $chargeMaterialCourseIds = [];
            $materialHalfCharges = [];
        }

        // 擋下已收過的半年教材
        $asOf = $startDate ?? Carbon::today()->toDateString();
        $subjects = EnrollmentPricing::subjectsForStudent($student);
        $subjectsById = collect($subjects)->keyBy('id')->all();
        $statusCourseIds = array_values(array_unique(array_map(
            fn (array $row): int => (int) $row['course_id'],
            $materialHalfCharges
        )));
        $materialStatus = MaterialHalfYear::statusForCourses(
            $student,
            $statusCourseIds,
            $asOf,
            $subjectsById
        );
        if ($edit !== null) {
            $materialStatus = $this->releaseEditedMaterial($materialStatus, $edit['material_halves']);
        }
        $statusKey = [];
        foreach ($materialStatus as $row) {
            $statusKey[$row['course_id'].'-'.$row['period_half'].'-'.$row['period_year']] = $row;
        }
        foreach ($materialHalfCharges as $charge) {
            $key = $charge['course_id'].'-'.$charge['period_half'].'-'.$charge['period_year'];
            $status = $statusKey[$key] ?? null;
            if ($status !== null && ! $status['can_charge']) {
                return back()->withErrors([
                    'material_half_charges' => '部分科目該半年教材已收過，請取消勾選後再送出。',
                ]);
            }
        }

        $feeDiscount = null;
        $feeDiscountId = isset($validated['fee_discount_id'])
            ? (int) $validated['fee_discount_id']
            : null;
        if ($feeDiscountId !== null) {
            $feeDiscount = FeeDiscount::query()
                ->active()
                ->availableOn($asOf)
                ->forGrade($student->grade_level_id !== null ? (int) $student->grade_level_id : null)
                ->whereKey($feeDiscountId)
                ->first();
            if ($feeDiscount === null) {
                return back()->withErrors([
                    'fee_discount_id' => '所選優惠不存在、已停用、已過期，或不適用此學生年級。',
                ]);
            }
        }

        if ($useGrade9Package) {
            // 上課帳期仍需至少勾一個月；應收金額固定依收費設定期別均攤，與勾選無關
            $attendanceMonthKeys = [];
            if ($courseMonths !== null) {
                foreach ($courseMonths as $keys) {
                    foreach ($keys as $key) {
                        $attendanceMonthKeys[] = (string) $key;
                    }
                }
            }
            if (array_values(array_unique($attendanceMonthKeys)) === []) {
                return back()->withErrors([
                    'sessions' => '請至少勾選一個上課帳期月份。',
                ]);
            }

            try {
                $quote = Grade9AnnualPackage::quote(
                    $student,
                    $validated['course_ids'],
                    (string) $startDate,
                    $grade9Package,
                );
            } catch (\InvalidArgumentException $e) {
                return back()->withErrors([
                    'sessions' => $e->getMessage(),
                ]);
            }
        } else {
            $quote = EnrollmentPricing::quote(
                $student,
                $validated['course_ids'],
                $validated['pay_cycle'],
                $validated['sessions'],
                0,
                $startDate,
                $chargeMaterialCourseIds,
                $materialHalfCharges,
                $courseMonths,
            );
        }

        if ($quote['lines'] === []) {
            return back()->withErrors(['course_ids' => '所選課目沒有適用的收費設定，請先在收費設定中勾選課目。']);
        }
        if (count($quote['lines']) !== count(array_unique(array_map('intval', $validated['course_ids'])))) {
            return back()->withErrors(['course_ids' => '部分所選課目沒有適用的收費設定，請先完成收費設定設定。']);
        }

        $months = $quote['months'] ?? [];
        if ($months === []) {
            return back()->withErrors(['sessions' => '請至少選擇一個上課日。']);
        }

        // 方案模式可不依賴堂次；一般模式仍需堂次
        if (! $useGrade9Package && ($validated['sessions'] ?? []) === []) {
            return back()->withErrors(['sessions' => '請至少選擇一個上課日。']);
        }

        $tuitionTotal = (int) $quote['tuition_total'];
        $materialTotal = (int) $quote['material_total'];
        $subtotal = $tuitionTotal + $materialTotal;
        // 優惠只折學費，不套用教材／耗材
        $allowance = $feeDiscount !== null
            ? $feeDiscount->computeAllowance($tuitionTotal)
            : (int) ($validated['allowance'] ?? 0);
        $allowance = min($tuitionTotal, max(0, $allowance));
        $quote['grand_total'] = max(0, $subtotal - $allowance);

        $overlapQuery = Reconciliation::query()
            ->with('course:id,name')
            ->where('student_id', $student->id)
            ->where('status', '!=', 'cancelled')
            ->where(function ($q) use ($quote, $months): void {
                foreach ($quote['lines'] as $line) {
                    foreach ($line['billing_months'] ?? $months as $month) {
                        $q->orWhere(fn ($w) => $w
                            ->where('course_id', (int) $line['course_id'])
                            ->where('billing_year', (int) $month['y'])
                            ->where('billing_month', (int) $month['m']));
                    }
                }
            });
        if ($edit !== null) {
            $overlapQuery->whereNotIn('id', $edit['reconciliation_ids']);
        }
        $overlap = $overlapQuery
            ->orderBy('billing_year')
            ->orderBy('billing_month')
            ->get(['course_id', 'billing_year', 'billing_month'])
            ->map(fn (Reconciliation $r): string => ($r->course?->name ? $r->course->name.' ' : '').$r->billing_year.'/'.$r->billing_month)
            ->unique()
            ->values()
            ->all();
        if ($overlap !== []) {
            return back()->withErrors([
                'sessions' => '以下月份已有收款紀錄：'.implode('、', $overlap).'。請改從收款明細按「編輯」修改。',
            ]);
        }

        $manualReceiptNo = isset($validated['receipt_no'])
            ? trim((string) $validated['receipt_no'])
            : '';
        $manualReceiptNo = $manualReceiptNo === '' ? null : $manualReceiptNo;

        $receiptNo = DB::transaction(function () use (
            $student,
            $validated,
            $quote,
            $allowance,
            $feeDiscount,
            $manualReceiptNo,
            $materialHalfCharges,
            $asOf,
            $edit,
        ): ?string {
            if ($edit !== null) {
                Reconciliation::query()->whereIn('id', $edit['reconciliation_ids'])->delete();
                if ($edit['material_payment_ids'] !== []) {
                    StudentMaterialPayment::query()->whereIn('id', $edit['material_payment_ids'])->delete();
                }
            }

            $receiptNo = BillingRenewal::persistQuote(
                $student,
                $validated['pay_cycle'],
                $quote,
                $allowance,
                $feeDiscount?->id,
                $feeDiscount?->label(),
                $manualReceiptNo,
                $edit['paid_date'] ?? null,
                $edit['settled_by_user_id'] ?? null,
            );

            MaterialHalfYear::recordCharges(
                $student,
                $materialHalfCharges,
                $asOf,
                auth()->id(),
            );

            return $receiptNo;
        });

        $message = match (true) {
            $edit !== null => '已更新收款資料。',
            $useGrade9Package => (function () use ($grade9Package): string {
                $startMonth = (int) ($grade9Package['start_month'] ?? 7);
                $endMonth = (int) ($grade9Package['end_month'] ?? 12);
                $endNextYear = ! empty($grade9Package['end_next_year']);
                $periodCount = max(1, CustomBillingPeriod::monthCount($startMonth, $endMonth, $endNextYear));
                $spanLabel = $startMonth === $endMonth && ! $endNextYear
                    ? sprintf('%d 月', $startMonth)
                    : ($endNextYear
                        ? sprintf('%d–隔年 %d 月', $startMonth, $endMonth)
                        : sprintf('%d–%d 月', $startMonth, $endMonth));

                return sprintf(
                    '已確認%s（%s共 %d 期，合計 %s，含教材）。',
                    $grade9Package['label'] ?? '國三年繳方案',
                    $spanLabel,
                    $periodCount,
                    number_format((int) ($grade9Package['total'] ?? 0)),
                );
            })(),
            default => '已確認收款並產生帳期。',
        };
        if (is_string($receiptNo) && $receiptNo !== '') {
            $message .= '單據編號：'.$receiptNo;
        }

        if ($embed) {
            return to_route('student-payments.create', [
                'student_id' => $student->id,
                'embed' => 1,
                'saved' => 1,
            ])->with('success', $message);
        }

        if ($edit === null && ! empty($validated['return_grade_level_id'])) {
            return to_route('student-payments.create', [
                'grade_level_id' => (int) $validated['return_grade_level_id'],
            ])->with('success', $student->name.'：'.$message);
        }

        $first = $months[0];
        $last = $months[count($months) - 1];

        return to_route('student-payments.show', [
            'student' => $student,
            'from_year' => (int) $first['y'],
            'from_month' => (int) $first['m'],
            'to_year' => (int) $last['y'],
            'to_month' => (int) $last['m'],
        ])->with('success', $message);
    }

    /** 一鍵依最近一次科目＋繳別產生下一期帳 */
    public function renewNext(Student $student): RedirectResponse
    {
        $this->authorizeTeacherCanViewStudent($student);

        $snapshot = BillingRenewal::lastBillingSnapshot($student);
        if ($snapshot === null) {
            return back()->withErrors(['renewal' => '尚無可用的收款紀錄，請先用「新增收款」產生第一期帳。']);
        }

        $plan = BillingRenewal::perCourseNextPeriod(
            $student,
            $snapshot['course_ids'],
            BillingRenewal::nextStartDate($snapshot['end_year'], $snapshot['end_month']),
            $snapshot['pay_cycle'],
        );
        $startDate = $plan['start_date'];
        $sessions = $plan['sessions'];

        if ($sessions === []) {
            return back()->withErrors(['renewal' => '無法依科目上課日預選堂次，請確認課程已設定上課時段後再試，或改用「新增收款」。']);
        }

        $subjectsById = collect(EnrollmentPricing::subjectsForStudent($student))->keyBy('id')->all();
        $materialCharges = MaterialHalfYear::autoChargesForCourseMonths(
            $student,
            $plan['course_months'],
            $subjectsById,
        );

        $quote = EnrollmentPricing::quote(
            $student,
            $snapshot['course_ids'],
            $snapshot['pay_cycle'],
            $sessions,
            0,
            $startDate,
            [],
            $materialCharges,
            $plan['split'] ? $plan['course_months'] : null,
        );

        if ($quote['lines'] === []) {
            return back()->withErrors(['renewal' => '所選課目沒有適用的收費設定，請先完成收費設定設定。']);
        }

        $months = $quote['months'] ?? [];
        if ($months === []) {
            return back()->withErrors(['renewal' => '無法推導下一期帳期月份。']);
        }

        foreach ($quote['lines'] as $line) {
            if (BillingRenewal::hasPaidConflicts($student, [(int) $line['course_id']], $line['billing_months'] ?? $months)) {
                return back()->withErrors(['renewal' => '下一期帳期中已有已繳紀錄，請勿重複產生。']);
            }
        }

        $receiptNo = DB::transaction(function () use ($student, $snapshot, $quote, $materialCharges, $startDate): ?string {
            $receiptNo = BillingRenewal::persistQuote($student, $snapshot['pay_cycle'], $quote, 0);
            MaterialHalfYear::recordCharges($student, $materialCharges, $startDate, auth()->id());

            return $receiptNo;
        });

        $label = BillingRenewal::renewButtonLabel($snapshot['pay_cycle']);
        $message = "已確認收款並{$label}（自 {$startDate} 起算）。";
        if ((int) ($quote['material_total'] ?? 0) > 0) {
            $message .= '已含教材 '.number_format((int) $quote['material_total']).'。';
        }
        if (is_string($receiptNo) && $receiptNo !== '') {
            $message .= '單據編號：'.$receiptNo;
        }

        return to_route('student-payments.show', $student)
            ->with('success', $message);
    }

    /**
     * @param  list<array<string, mixed>>  $subjects
     * @return list<string>
     */
    private function warnings(Student $student, array $subjects): array
    {
        $warnings = [];
        if ($student->grade_level_id === null) {
            $warnings[] = '此學生尚未設定年級，無法對應收費設定。';
        }
        if ($subjects === []) {
            $warnings[] = '沒有適用此學生年級的可報名課目。';
        }
        $missingPlan = collect($subjects)->contains(fn (array $s): bool => empty($s['fee_plan_id']));
        if ($missingPlan) {
            $warnings[] = '部分課目尚未綁定此學年、年級適用的收費設定，價格顯示為 0。';
        }
        $missingWeekdays = collect($subjects)->contains(
            fn (array $s): bool => ($s['material_unit'] ?? '') === 'class_day'
                && (int) ($s['material'] ?? 0) > 0
                && ($s['weekdays'] ?? []) === []
        );
        if ($missingWeekdays) {
            $warnings[] = '部分科目採「每日耗材」計費，但課程尚未設定上課日，耗材會算成 0。請至課程管理勾選上課日。';
        }

        return $warnings;
    }

    private function authorizeTeacherCanViewStudent(Student $student): void
    {
        $user = auth()->user();
        if ($user?->role !== User::ROLE_TEACHER) {
            return;
        }

        $teacherId = $user->teacher?->id;
        if ($teacherId === null) {
            abort(403);
        }

        $ok = $student->enrollments()
            ->whereHas('classroom', fn ($q) => $q->where('teacher_id', $teacherId))
            ->exists();

        if (! $ok) {
            abort(403);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function filterRosterRowsForTeacher(array $rows): array
    {
        $user = auth()->user();
        if ($user === null) {
            return $rows;
        }

        return PaymentNoticeExport::filterRowsForUser($rows, $user);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function filterRosterRowsByManualAdjusted(array $rows, string $manualAdjusted): array
    {
        if ($manualAdjusted !== '0' && $manualAdjusted !== '1') {
            return $rows;
        }

        $want = $manualAdjusted === '1';

        return array_values(array_filter(
            $rows,
            fn (array $row): bool => (bool) ($row['fee_overridden'] ?? false) === $want
        ));
    }

    private function restrictReconciliationsForTeacher($query): void
    {
        $user = auth()->user();
        if ($user?->role !== User::ROLE_TEACHER) {
            return;
        }

        $teacherId = $user->teacher?->id;
        if ($teacherId === null) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->whereHas('student.enrollments.classroom', fn ($builder) => $builder->where('teacher_id', $teacherId));
    }

    /**
     * @param  list<string>  $statuses
     */
    private function groupStatus(array $statuses): string
    {
        if ($statuses !== [] && collect($statuses)->every(fn (string $status): bool => $status === 'paid')) {
            return 'paid';
        }
        if ($statuses !== [] && collect($statuses)->every(fn (string $status): bool => $status === 'cancelled')) {
            return 'cancelled';
        }
        if ($statuses !== [] && collect($statuses)->every(fn (string $status): bool => $status === 'unpaid')) {
            return 'unpaid';
        }

        return 'partial';
    }
}
