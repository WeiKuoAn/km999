<script setup lang="ts">
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import PageHeader from '@/components/layout/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    classroomCalendarSurface,
    normalizeClassroomHex,
} from '@/lib/classroomColor';
import { studentStatusLabel, studentStatusPillClass } from '@/lib/studentStatus';
import {
    billingBaselineSessions,
    billingMonthOptions,
    billingMonthsFromSpan,
    buildDefaultSessionEntries,
    countSessionsForCourse,
    defaultBillingMonths,
    formatWeekdays,
    monthKey,
    monthsFromDates,
    parseMonthKey,
    proratedMonthTuitionExact,
    uniqueDatesFromSessions,
} from '@/lib/weekdayDates';
import type { SessionEntry, YearMonth } from '@/lib/weekdayDates';

type Subject = {
    id: number;
    name: string;
    color: string | null;
    category: string | null;
    pricing_group: string;
    pricing_group_label: string;
    unit: string;
    session_block_size?: number | null;
    periods?: Array<{
        start_month: number;
        end_month: number;
        total_price: number;
        double_price?: number | null;
        triple_price?: number | null;
    }>;
    list: number;
    q_single: number;
    material: number;
    material_unit: string;
    weekdays: number[];
    start_date?: string | null;
    end_date?: string | null;
    fee_plan_id: number | null;
    group_name: string | null;
    allow_annual?: boolean;
    annual_start_month?: number | null;
    annual_end_month?: number | null;
    annual_end_next_year?: boolean;
    annual_price?: number | null;
    /** 國三期別：5 月學費折半（年繳優惠不套用） */
    may_half_tuition?: boolean;
};

type StudentInfo = {
    id: number;
    student_code: string | null;
    name: string;
    grade_name: string | null;
    grade_code?: number | null;
    grade_level_id?: number | null;
    academic_year_name: string | null;
};

type StudentOption = {
    id: number;
    student_code: string | null;
    name: string;
    grade_name: string | null;
    status: string;
};

type EditContext = {
    from: string;
    to: string;
    period_label: string;
    month_keys: string[];
    course_months?: Record<string, string[]>;
    receipt_no: string | null;
    fee_discount_id: number | null;
    allowance: number;
    material_halves: Array<{
        course_id: number;
        period_year: number;
        period_half: string;
        amount: number;
    }>;
};

type GradeStudent = {
    id: number;
    student_code: string | null;
    name: string;
    status: string;
    paid_through: string | null;
};

const props = defineProps<{
    edit?: EditContext | null;
    embed?: boolean;
    embed_saved?: boolean;
    grade_levels?: Array<{ id: number; name: string }>;
    grade_filter?: number | null;
    grade_students?: GradeStudent[];
    return_grade_level_id?: number | null;
    student: StudentInfo | null;
    subjects: Subject[];
    warnings: string[];
    has_prior_payments?: boolean;
    suggested_start_date?: string | null;
    suggested_course_ids?: number[];
    suggested_pay_cycle?: 'monthly' | 'quarterly' | 'annual' | null;
    suggested_course_months?: Record<string, string[]> | null;
    enrolled_course_ids?: number[];
    /** 從繳費名單帶入，確認收款應對齊此金額 */
    roster_fee?: number | null;
    /** 名單覆寫的折讓／優惠（重開編輯要帶回） */
    roster_allowance?: number | null;
    roster_fee_discount_id?: number | null;
    roster_period?: { start_year: number; start_month: number } | null;
    /** 名單編輯模式：可改科目／月份，存回名單不開帳 */
    roster_edit?: boolean;
    bundles?: Array<{
        id: number;
        name: string;
        min_courses: number;
        sort_order?: number;
        course_ids: number[];
        course_prices: Record<string | number, number | null>;
    }>;
    material_status?: Array<{
        course_id: number;
        can_charge: boolean;
        amount: number;
        period_year: number;
        period_half: string;
        period_label: string;
        months_label?: string;
        paid_at: string | null;
        note: string | null;
    }>;
    fee_discounts?: Array<{
        id: number;
        name: string;
        type: 'amount' | 'percent';
        value: number;
        label: string;
    }>;
    grade9_package?: {
        eligible: boolean;
        packages?: Array<{
            code: string;
            label: string;
            total: number;
            monthly_total: number;
            required_course_ids: number[];
            required_count: number;
            ready: boolean;
            start_month?: number;
            end_month?: number;
            end_next_year?: boolean;
        }>;
        required_course_ids: number[];
        required_count: number;
        total: number;
        monthly_total: number;
        months_label: string;
        reason: string | null;
    } | null;
    annual_intent?: {
        fee_plan_id: number | null;
        package_label: string | null;
        package_total: number | null;
        deposit?: number | null;
        next_fee?: number | null;
        pay_cycle?: string | null;
        course_months?: string[] | null;
        note: string | null;
        is_annual: boolean;
    } | null;
}>();

const page = usePage();
const successMessage = computed(
    () => (page.props.flash as { success?: string } | undefined)?.success,
);

const hasPriorPayments = computed(() => !!props.has_prior_payments);
const suggestedStartDate = computed(() => props.suggested_start_date ?? null);

const defaultCourseIds = (): number[] => {
    const suggested = (props.suggested_course_ids ?? []).filter((id) =>
        props.subjects.some((s) => s.id === id),
    );

    if (suggested.length > 0) {
        return [...suggested];
    }

    // 全新報名：預選最多兩門已設定價目的核心科
    return props.subjects
        .filter((s) => s.fee_plan_id !== null && s.pricing_group === 'core')
        .slice(0, 2)
        .map((s) => s.id);
};

const defaultPayCycle = (): 'monthly' | 'quarterly' | 'annual' => {
    const cycle = props.suggested_pay_cycle;

    if (cycle === 'monthly' || cycle === 'quarterly' || cycle === 'annual') {
        return cycle;
    }

    return 'quarterly';
};

const query = ref(
    props.student
        ? `${props.student.student_code ? `${props.student.student_code} ` : ''}${props.student.name}`.trim()
        : '',
);
const results = ref<StudentOption[]>([]);
const loading = ref(false);
const open = ref(false);
const searchError = ref('');
let timer: ReturnType<typeof setTimeout> | null = null;
let abortController: AbortController | null = null;

const selected = ref<number[]>(defaultCourseIds());
const payCycle = ref<'monthly' | 'quarterly' | 'annual'>(defaultPayCycle());
const editContext = computed(() => props.edit ?? null);
const isEditMode = computed(() => editContext.value !== null);

const editBackHref = computed(() => {
    const edit = editContext.value;

    if (!edit && props.return_grade_level_id) {
        return `/student-payments/create?grade_level_id=${props.return_grade_level_id}`;
    }

    if (!edit || !props.student) {
        return '/student-payments';
    }

    const from = parseMonthKey(edit.from);
    const to = parseMonthKey(edit.to);

    if (!from || !to) {
        return `/student-payments/${props.student.id}`;
    }

    return `/student-payments/${props.student.id}?from_year=${from.y}&from_month=${from.m}&to_year=${to.y}&to_month=${to.m}`;
});

const initialDiscountId = (): number | null => {
    const id = props.edit?.fee_discount_id ?? props.roster_fee_discount_id ?? null;

    return id !== null && (props.fee_discounts ?? []).some((d) => d.id === id)
        ? id
        : null;
};

const allowance = ref(
    props.edit?.allowance ??
        (props.roster_allowance != null && props.roster_allowance > 0
            ? Number(props.roster_allowance)
            : 0),
);
const selectedDiscountId = ref<number | null>(initialDiscountId());
const receiptNo = ref(props.edit?.receipt_no ?? '');
const startDate = ref(
    hasPriorPayments.value && suggestedStartDate.value
        ? suggestedStartDate.value
        : new Date().toISOString().slice(0, 10),
);
const sessions = ref<SessionEntry[]>([]);
/** 帳期月份勾選（例：8 月不足 + 9–11 季繳連續） */
const selectedMonthKeys = ref<string[]>([]);
/** 各科分開勾帳期月份；開啟時 selectedMonthKeys 為各科月份聯集 */
const splitByCourse = ref(false);
const courseMonthKeys = ref<Record<number, string[]>>({});
/** 教材費大總覽（勾了才展開各科半年） */
const chargeMaterialMaster = ref(false);
/** 耗材 class_day 科目 id */
const chargeConsumableIds = ref<number[]>([]);
/** 各科半年勾選與金額：key = `${courseId}-${year}-H1|H2` */
const materialHalfState = ref<
    Record<string, { checked: boolean; amount: number }>
>({});
/** 使用者手動勾／取消過的半年（不再被自動預設覆蓋） */
const materialManualKeys = ref<Set<string>>(new Set());

type MaterialStatusRow = NonNullable<typeof props.material_status>[number];
type HalfPeriod = { year: number; half: 'H1' | 'H2' };

const materialStatusRows = computed(() => props.material_status ?? []);

const halfKey = (courseId: number, year: number, half: string) =>
    `${courseId}-${year}-${half}`;

const materialStatusByKey = computed(() => {
    const map = new Map<string, MaterialStatusRow>();

    for (const row of materialStatusRows.value) {
        map.set(halfKey(row.course_id, row.period_year, row.period_half), row);
    }

    return map;
});

const materialPeriodYear = computed(() => {
    if (startDate.value && startDate.value.length >= 4) {
        return Number(startDate.value.slice(0, 4));
    }

    return new Date().getFullYear();
});

const selectedYearMonths = computed(() =>
    selectedMonthKeys.value
        .map((key) => key.split('-').map(Number))
        .filter(([y, m]) => y > 0 && m > 0)
        .map(([y, m]) => ({ y, m }))
        .sort((a, b) => a.y * 12 + a.m - (b.y * 12 + b.m)),
);

/** 起算年上／下半年＋帳期跨到的其他半年（例：2026/12–2027/2 → 多一個 2027 上半年） */
const materialPeriods = computed<HalfPeriod[]>(() => {
    const year = materialPeriodYear.value;
    const periods: HalfPeriod[] = [
        { year, half: 'H1' },
        { year, half: 'H2' },
    ];

    for (const { y, m } of selectedYearMonths.value) {
        const half = m <= 6 ? 'H1' : 'H2';

        if (!periods.some((p) => p.year === y && p.half === half)) {
            periods.push({ year: y, half });
        }
    }

    return periods.sort(
        (a, b) => a.year * 2 + (a.half === 'H1' ? 0 : 1) - (b.year * 2 + (b.half === 'H1' ? 0 : 1)),
    );
});

/** 該科帳期月份（分科模式用各科自己的月份） */
const courseYearMonths = (courseId: number) =>
    splitByCourse.value && courseMonthKeys.value[courseId]
        ? courseMonthKeys.value[courseId]
              .map((key) => key.split('-').map(Number))
              .map(([y, m]) => ({ y, m }))
        : selectedYearMonths.value;

/** 該半年是否已勾閘道月：H1＝1 月、H2＝7 月（其他月份不收教材） */
const hasMaterialGateMonth = (period: HalfPeriod, courseId: number) => {
    const gateMonth = period.half === 'H1' ? 1 : 7;

    return courseYearMonths(courseId).some(
        ({ y, m }) => y === period.year && m === gateMonth,
    );
};

/** 僅當帳期有勾該半年的 1 月（H1）或 7 月（H2）才預設加收教材 */
const isHalfSuggested = (period: HalfPeriod, courseId: number) =>
    hasMaterialGateMonth(period, courseId);

/** 教材年費 ÷ 2；1–6、7–12 各收一次（需打勾） */
const semiAnnualMaterialFee = (annualOrTermFee: number) =>
    annualOrTermFee > 0 ? Math.round(annualOrTermFee / 2) : 0;

const syncDefaultMaterialChecks = () => {
    if (isGrade9PackageMode.value) {
        chargeMaterialMaster.value = false;
        chargeConsumableIds.value = [];
        materialHalfState.value = {};

        return;
    }

    const consumables: number[] = [];
    const nextHalf: Record<string, { checked: boolean; amount: number }> = {
        ...materialHalfState.value,
    };
    let autoAdded = false;

    for (const id of selected.value) {
        const s = props.subjects.find((x) => x.id === id);

        if (!s || !s.material) {
            continue;
        }

        if (s.material_unit === 'class_day') {
            consumables.push(id);
            continue;
        }

        const semi = semiAnnualMaterialFee(s.material);

        for (const period of materialPeriods.value) {
            const key = halfKey(id, period.year, period.half);
            const status = materialStatusByKey.value.get(key);
            const locked = !!(status && !status.can_charge);
            const prev = nextHalf[key];
            const gateOk = hasMaterialGateMonth(period, id);
            // 沒勾 1／7 月一律不收；有閘道月才自動勾（編輯／手動可改）
            const checked = locked
                ? false
                : !gateOk
                  ? false
                  : props.edit || materialManualKeys.value.has(key)
                    ? !!prev?.checked
                    : true;

            if (checked && !prev?.checked) {
                autoAdded = true;
            }

            nextHalf[key] = {
                checked,
                amount:
                    prev?.amount && prev.amount > 0
                        ? prev.amount
                        : (status?.amount ?? semi),
            };
        }
    }

    // 清掉已不在選課或已不在帳期內的半年
    for (const key of Object.keys(nextHalf)) {
        const [courseId, year, half] = key.split('-');

        if (
            !selected.value.includes(Number(courseId)) ||
            !materialPeriods.value.some(
                (p) => p.year === Number(year) && p.half === half,
            )
        ) {
            delete nextHalf[key];
        }
    }

    chargeConsumableIds.value = consumables;
    materialHalfState.value = nextHalf;

    if (autoAdded) {
        chargeMaterialMaster.value = true;
    }
};

/** 依繳別決定預選／可瀏覽堂次月數 */
/** 年繳方案期數（依收費設定起迄月） */
const activePackageMonthCount = computed(() => {
    const pack = activeGrade9Package.value;
    if (!pack) {
        return 0;
    }
    return billingMonthsFromSpan(
        2000,
        Number(pack.start_month ?? 7),
        Number(pack.end_month ?? 12),
        !!pack.end_next_year,
    ).length;
});

const packageMonthsLabel = (pack: {
    start_month?: number;
    end_month?: number;
    end_next_year?: boolean;
}): string => {
    const start = Number(pack.start_month ?? 7);
    const end = Number(pack.end_month ?? 12);
    if (start === end && !pack.end_next_year) {
        return `${start} 月`;
    }
    return pack.end_next_year ? `${start}–隔年 ${end} 月` : `${start}–${end} 月`;
};

const activePackageMonthsLabel = computed(() => {
    const pack = activeGrade9Package.value;
    return pack ? packageMonthsLabel(pack) : '7–12 月';
});

const sessionMonthSpan = computed(() => {
    if (isGrade9PackageMode.value) {
        return Math.max(1, activePackageMonthCount.value || 6);
    }

    switch (payCycle.value) {
        case 'monthly':
            return 1;
        case 'annual':
            return 12;
        default:
            return 3;
    }
});

const grade9Package = computed(() => props.grade9_package ?? null);
const annualIntent = computed(() => props.annual_intent ?? null);

const grade9Packages = computed(
    () =>
        (grade9Package.value?.packages ?? []).filter(
            (p) => p.ready && p.required_course_ids.length > 0,
        ),
);

const idsEqual = (a: number[], b: number[]) => {
    if (a.length !== b.length) {
        return false;
    }
    const left = [...a].sort((x, y) => x - y);
    const right = [...b].sort((x, y) => x - y);
    return left.every((id, i) => id === right[i]);
};

const activeGrade9Package = computed(() => {
    if (payCycle.value !== 'annual') {
        return null;
    }
    if (!startDate.value || startDate.value.length < 7) {
        return null;
    }
    const startMonth = Number(startDate.value.slice(5, 7));
    return (
        grade9Packages.value.find(
            (p) =>
                Number(p.start_month ?? 7) === startMonth &&
                idsEqual(p.required_course_ids, selected.value),
        ) ?? null
    );
});

const isGrade9PackageMode = computed(() => activeGrade9Package.value !== null);

/** 續繳且帳期起算月對不到任一方案起始月時不可硬改 */
const canApplyGrade9Package = computed(() => {
    if (!grade9Package.value?.eligible || grade9Packages.value.length === 0) {
        return false;
    }

    if (!hasPriorPayments.value) {
        return true;
    }

    const suggested = suggestedStartDate.value;

    if (!suggested || suggested.length < 7) {
        return true;
    }

    const month = Number(suggested.slice(5, 7));
    return grade9Packages.value.some(
        (p) => Number(p.start_month ?? 7) === month,
    );
});

const applyGrade9Package = (code?: string) => {
    const pack =
        (code
            ? grade9Packages.value.find((p) => p.code === code)
            : grade9Packages.value[0]) ?? null;

    if (!pack || pack.required_course_ids.length === 0) {
        return;
    }

    if (!canApplyGrade9Package.value) {
        return;
    }

    const year =
        hasPriorPayments.value && suggestedStartDate.value
            ? Number(suggestedStartDate.value.slice(0, 4))
            : startDate.value
              ? Number(startDate.value.slice(0, 4))
              : new Date().getFullYear();
    selected.value = [...pack.required_course_ids];
    payCycle.value = 'annual';
    const startMonth = String(pack.start_month ?? 7).padStart(2, '0');
    startDate.value =
        hasPriorPayments.value && suggestedStartDate.value
            ? suggestedStartDate.value
            : `${year}-${startMonth}-01`;
    selectedDiscountId.value = null;
    allowance.value = 0;
    chargeMaterialMaster.value = false;
    chargeConsumableIds.value = [];
    materialHalfState.value = {};
    selectedMonthKeys.value = [];
    syncSuggestedMonths();
    refillSessionDates();
};

/** 顯示用課程名：去掉結尾「課／班」，科研／高瞻等保留 */
const shortCourseLabel = (name: string): string => {
    const trimmed = name.trim().replace(/(課|班)$/u, '');

    return trimmed !== '' ? trimmed : name;
};

type MonthCourseLine = {
    id: number;
    name: string;
    tuition: number;
    material: number;
    subtotal: number;
};

type MonthBreakdownRow = {
    y: number;
    m: number;
    label: string;
    tuition: number;
    material: number;
    subtotal: number;
    courses: MonthCourseLine[];
    prorateHints: string[];
    materialHalfHint: string | null;
};

/** 國三方案：依該月合計均攤各科（與後端 allocateRoundedAmounts 同邏輯） */
const packageShareForCourse = (monthTotal: number, index: number, count: number) => {
    const n = Math.max(1, count);
    const base = Math.floor(monthTotal / n);
    const rem = monthTotal % n;

    return base + (index < rem ? 1 : 0);
};

/** 方案總額固定均攤到收費設定期別（與帳期／上課勾選月份無關） */
const packageMonthBreakdown = computed((): MonthBreakdownRow[] => {
    if (!isGrade9PackageMode.value || !startDate.value) {
        return [];
    }

    const pack = activeGrade9Package.value;
    const year = Number(startDate.value.slice(0, 4));
    const ids = [...selected.value];
    const n = ids.length;
    const total = pack?.total ?? 120000;
    const feeMonths = billingMonthsFromSpan(
        year,
        Number(pack?.start_month ?? 7),
        Number(pack?.end_month ?? 12),
        !!pack?.end_next_year,
    );
    if (feeMonths.length === 0) {
        return [];
    }

    const periodCount = feeMonths.length;
    const baseMonthly = Math.floor(total / periodCount);
    const remMonthly = total % periodCount;

    return feeMonths.map((month, index) => {
        const monthly = baseMonthly + (index < remMonthly ? 1 : 0);
        const courses: MonthCourseLine[] = ids.map((id, courseIndex) => {
        const s = props.subjects.find((x) => x.id === id);
            const share = packageShareForCourse(monthly, courseIndex, n);

            return {
                id,
                name: shortCourseLabel(s?.name ?? String(id)),
                tuition: share,
                material: 0,
                subtotal: share,
            };
        });

        return {
            y: month.y,
            m: month.m,
            label: `${month.y}/${month.m}`,
            tuition: monthly,
            material: 0,
            subtotal: monthly,
            courses,
            prorateHints: [],
            materialHalfHint: null,
        };
    });
});

const selectedMonths = computed((): YearMonth[] =>
    selectedMonthKeys.value
        .map((key) => parseMonthKey(key))
        .filter((m): m is YearMonth => m !== null)
        .sort((a, b) => a.y - b.y || a.m - b.m),
);

/** 暫時開放補登：帳期月份最早可選到此日所在月份 */
const BACKFILL_FROM = '2026-07-01';

/** 年繳方案可勾月份：起算年整年（1–12）＋方案均攤期（可能跨年），供預收對應整年上課 */
const packageSelectableMonths = (
    startDateStr: string,
    pack: {
        start_month?: number;
        end_month?: number;
        end_next_year?: boolean;
    },
): YearMonth[] => {
    const year = Number(startDateStr.slice(0, 4));
    const byKey = new Map<string, YearMonth>();

    for (const month of defaultBillingMonths(`${year}-01-01`, 12)) {
        byKey.set(monthKey(month.y, month.m), month);
    }

    for (const month of billingMonthsFromSpan(
        year,
        Number(pack.start_month ?? 7),
        Number(pack.end_month ?? 12),
        !!pack.end_next_year,
    )) {
        byKey.set(monthKey(month.y, month.m), month);
    }

    return [...byKey.values()].sort((a, b) => a.y - b.y || a.m - b.m);
};

const monthCheckboxOptions = computed(() => {
    if (!startDate.value) {
        return [];
    }

    // 年繳方案：顯示整年月份（費用仍只均攤到收費設定的方案期）
    if (isGrade9PackageMode.value && activeGrade9Package.value) {
        return packageSelectableMonths(
            startDate.value,
            activeGrade9Package.value,
        ).map((m) => ({
            key: monthKey(m.y, m.m),
            label: `${m.m}月`,
            yearLabel: `${m.y}/${m.m}`,
            y: m.y,
            m: m.m,
        }));
    }

    const from = startDate.value < BACKFILL_FROM ? startDate.value : BACKFILL_FROM;
    const extra =
        (Number(startDate.value.slice(0, 4)) - Number(from.slice(0, 4))) * 12 +
        (Number(startDate.value.slice(5, 7)) - Number(from.slice(5, 7)));
    // 一般年繳／自訂跨度：至少涵蓋 session 月數與已勾選月份（含隔年結束 >12）
    const span = Math.max(
        12,
        sessionMonthSpan.value,
        selectedMonthKeys.value.length,
    );

    return billingMonthOptions(from, span + Math.max(0, extra)).map((m) => ({
        key: monthKey(m.y, m.m),
        label: `${m.m}月`,
        yearLabel: `${m.y}/${m.m}`,
        y: m.y,
        m: m.m,
    }));
});

/** 勾選早於起算日的月份時，起算日會前移；前移後保留使用者勾選的月份 */
let pendingMonthKeys: string[] | null = null;
let pendingCourseMonths: Record<number, string[]> | null = null;

const monthKeyIndex = (key: string) => {
    const ym = parseMonthKey(key);

    return ym ? ym.y * 12 + ym.m : 0;
};

const sortMonthKeys = (keys: string[]) =>
    [...new Set(keys)]
        .filter((key) => monthKeyIndex(key) > 0)
        .sort((a, b) => monthKeyIndex(a) - monthKeyIndex(b));

/** 寫入各科月份，並把聯集同步到 selectedMonthKeys；允許某科月份為空（不強制留一個） */
const applyCourseMonths = (next: Record<number, string[]>) => {
    const cleaned: Record<number, string[]> = {};

    for (const id of selected.value) {
        const hasOwn = Object.prototype.hasOwnProperty.call(next, id);
        // 明確傳入（含 []）就照用；新選的科才沿用目前聯集
        const raw = hasOwn
            ? (next[id] ?? [])
            : (courseMonthKeys.value[id] ?? selectedMonthKeys.value);
        cleaned[id] = sortMonthKeys(raw);
    }

    courseMonthKeys.value = cleaned;
    selectedMonthKeys.value = sortMonthKeys(Object.values(cleaned).flat());
};

/* ── 自訂期別（與後端 CustomBillingPeriod 對齊） ─────────────────── */
type CustomPeriod = {
    start_month: number;
    end_month: number;
    total_price: number;
    double_price?: number | null;
    triple_price?: number | null;
};

const isCustomSubject = (s: Subject | undefined | null): boolean =>
    !!s && s.unit === 'custom_period' && Array.isArray(s.periods) && s.periods.length > 0;

/**
 * 同一收費設定下報名科數（單／雙／三科價）。
 * 與後端 EnrollmentPricing::feePlanSubjectCount 一致：本次勾選＋已報／續期科目。
 */
const feePlanSubjectCount = (s: Subject): number => {
    if (!s.fee_plan_id) {
        return 1;
    }

    const ids = new Set<number>();
    for (const id of [
        ...selected.value,
        ...(props.enrolled_course_ids ?? []),
    ]) {
        const peer = props.subjects.find((x) => x.id === id);
        if (peer?.fee_plan_id === s.fee_plan_id) {
            ids.add(id);
        }
    }

    return Math.max(1, ids.size);
};

const priceForSubjectCount = (period: CustomPeriod, count: number): number => {
    if (count >= 3 && period.triple_price != null && period.triple_price > 0) {
        return period.triple_price;
    }
    if (count >= 2 && period.double_price != null && period.double_price > 0) {
        return period.double_price;
    }

    return period.total_price;
};

const periodMonthNumbers = (start: number, end: number): number[] => {
    const months: number[] = [];
    let month = start;
    for (let i = 0; i < 12; i++) {
        months.push(month);
        if (month === end) break;
        month = (month % 12) + 1;
    }
    return months;
};

const periodForMonth = (
    periods: CustomPeriod[],
    y: number,
    m: number,
): (CustomPeriod & {
    month_count: number;
    start_key: number;
    end_key: number;
    label: string;
}) | null => {
    for (const period of periods) {
        const numbers = periodMonthNumbers(period.start_month, period.end_month);
        if (!numbers.includes(m)) continue;
        const crosses = period.start_month > period.end_month;
        const startYear = crosses && m < period.start_month ? y - 1 : y;
        const endYear = crosses ? startYear + 1 : startYear;
        return {
            ...period,
            month_count: numbers.length,
            start_key: startYear * 12 + period.start_month,
            end_key: endYear * 12 + period.end_month,
            label:
                period.start_month === period.end_month
                    ? `${period.start_month}月`
                    : `${period.start_month}–${period.end_month}月`,
        };
    }
    return null;
};

/** 從 fromKey 起到該期結束的月份（期中加入＝剩餘月份）；不在期別內則往後找最近一期 */
const customRemainingMonthKeys = (s: Subject, fromKey: number): string[] => {
    const periods = (s.periods ?? []) as CustomPeriod[];
    for (let probe = fromKey; probe < fromKey + 12; probe++) {
        const y = Math.floor((probe - 1) / 12);
        const m = ((probe - 1) % 12) + 1;
        const period = periodForMonth(periods, y, m);
        if (!period) continue;
        const labels: string[] = [];
        for (let key = probe; key <= period.end_key; key++) {
            labels.push(monthKey(Math.floor((key - 1) / 12), ((key - 1) % 12) + 1));
        }
        return labels;
    }
    return [];
};

const customPeriodsLabel = (s: Subject): string =>
    ((s.periods ?? []) as CustomPeriod[])
        .map(
            (p) =>
                (() => {
                    const months =
                        p.start_month === p.end_month
                            ? 1
                            : (() => {
                                  let n = 0;
                                  let m = p.start_month;
                                  for (let i = 0; i < 12; i++) {
                                      n++;
                                      if (m === p.end_month) break;
                                      m = (m % 12) + 1;
                                  }
                                  return n;
                              })();
                    const total = p.total_price * months;
                    return `${p.start_month === p.end_month ? `${p.start_month}月` : `${p.start_month}–${p.end_month}月`} $${total.toLocaleString()}（${p.total_price.toLocaleString()}/月）`;
                })(),
        )
        .join('；');

/** 整數分配（最大餘數法，與後端 allocateRoundedAmounts 一致） */
const allocateRounded = (exacts: number[]): number[] => {
    if (exacts.length === 0) return [];
    const target = Math.round(exacts.reduce((a, b) => a + b, 0));
    const floors = exacts.map((v) => Math.floor(v + 1e-9));
    const fracs = exacts.map((v, i) => v - floors[i]);
    let need = target - floors.reduce((a, b) => a + b, 0);
    const order = exacts.map((_, i) => i).sort((a, b) => fracs[b] - fracs[a] || a - b);
    for (let i = 0; i < need; i++) floors[order[i]]++;
    return floors;
};

/** 帳期是否剛好等於年繳起迄月（可跨年／隔年結束） */
const matchesAnnualMonthSpan = (
    months: Array<{ y: number; m: number }>,
    startMonth: number,
    endMonth: number,
    endNextYear = false,
): boolean => {
    if (
        months.length === 0 ||
        startMonth < 1 ||
        startMonth > 12 ||
        endMonth < 1 ||
        endMonth > 12
    ) {
        return false;
    }

    const first = months[0];
    if (!first || first.m !== startMonth) {
        return false;
    }

    const expected = billingMonthsFromSpan(
        first.y,
        startMonth,
        endMonth,
        endNextYear,
    );
    if (months.length !== expected.length) {
        return false;
    }

    return months.every(
        (row, i) => row.y === expected[i].y && row.m === expected[i].m,
    );
};

const usesAnnualPreferential = (s: Subject): boolean =>
    payCycle.value === 'annual' &&
    !!s.allow_annual &&
    s.annual_price != null &&
    s.annual_price > 0 &&
    matchesAnnualMonthSpan(
        courseBillingMonths(s.id),
        Number(s.annual_start_month ?? 7),
        Number(s.annual_end_month ?? 6),
        !!s.annual_end_next_year,
    );

/** 自訂期別各月金額：依報科數取每月單價 × 勾選月數；符合年繳優惠則均攤年繳金額 */
const customMonthAllocations = (s: Subject): Map<string, number> => {
    const out = new Map<string, number>();
    const months = courseBillingMonths(s.id);

    if (usesAnnualPreferential(s)) {
        const keys = months.map((month) => monthKey(month.y, month.m));
        const annual = Number(s.annual_price ?? 0);
        const amounts = allocateRounded(
            keys.map(() => annual / Math.max(1, keys.length)),
        );
        keys.forEach((key, i) => out.set(key, amounts[i]));
        return out;
    }

    const periods = (s.periods ?? []) as CustomPeriod[];
    const subjectCount = feePlanSubjectCount(s);
    const mayHalf = !!s.may_half_tuition;
    const groups = new Map<string, { monthly: number; keys: string[] }>();
    for (const month of months) {
        const key = monthKey(month.y, month.m);
        out.set(key, 0);
        const period = periodForMonth(periods, month.y, month.m);
        if (!period) continue;
        const groupKey = `${period.start_key}-${period.end_key}`;
        if (!groups.has(groupKey)) {
            groups.set(groupKey, {
                monthly: priceForSubjectCount(period, subjectCount),
                keys: [],
            });
        }
        groups.get(groupKey)!.keys.push(key);
    }
    for (const group of groups.values()) {
        const amounts = allocateRounded(group.keys.map(() => group.monthly));
        group.keys.forEach((key, i) => {
            const monthNum = Number(key.split('-')[1] ?? 0);
            const amount =
                mayHalf && monthNum === 5
                    ? Math.round(amounts[i] / 2)
                    : amounts[i];
            out.set(key, amount);
        });
    }
    return out;
};

const customTuition = (s: Subject): number =>
    [...customMonthAllocations(s).values()].reduce((a, b) => a + b, 0);

/** 編輯或建議帶入的各科月份不一致時，自動開啟分科模式 */
const splitSource = (): Record<number, string[]> | null => {
    const source = props.edit?.course_months ?? props.suggested_course_months;

    if (!source) {
        return null;
    }

    const entries = Object.entries(source)
        .map(([id, keys]) => [Number(id), sortMonthKeys(keys)] as const)
        .filter(([id, keys]) => selected.value.includes(id) && keys.length > 0);

    if (entries.length === 0) {
        return null;
    }

    // 自訂期別科目：即使只有一科或月份相同，也要分科帶入期別月份
    const hasCustom = entries.some(([id]) =>
        isCustomSubject(props.subjects.find((s) => s.id === id)),
    );

    if (entries.length < 2 && !hasCustom) {
        return null;
    }

    const first = entries[0][1].join(',');

    if (!hasCustom && entries.every(([, keys]) => keys.join(',') === first)) {
        return null;
    }

    return Object.fromEntries(entries);
};

const syncSuggestedMonths = () => {
    if (!startDate.value) {
        selectedMonthKeys.value = [];

        return;
    }

    // 有自訂期別科目時強制分科（各科月份依期別計算）
    if (
        !splitByCourse.value &&
        !isGrade9PackageMode.value &&
        selected.value.some((id) => isCustomSubject(props.subjects.find((s) => s.id === id)))
    ) {
        splitByCourse.value = true;
    }

    if (splitByCourse.value && !isGrade9PackageMode.value) {
        if (pendingCourseMonths !== null) {
            const next = pendingCourseMonths;
            pendingCourseMonths = null;
            applyCourseMonths(next);

            return;
        }

        // 起算日或繳別變動：各科從自己的第一個月（不早於起算月）重排一個週期
        const startIndex = monthKeyIndex(startDate.value.slice(0, 7));
        const next: Record<number, string[]> = {};

        for (const id of selected.value) {
            const subject = props.subjects.find((s) => s.id === id);
            const first = sortMonthKeys(courseMonthKeys.value[id] ?? [])[0];
            const firstIndex = first ? monthKeyIndex(first) : 0;
            const fromKey = firstIndex > startIndex ? firstIndex : startIndex;

            if (isCustomSubject(subject)) {
                // 自訂期別：從起算月到該期結束（期中加入只帶剩餘月份）
                next[id] = customRemainingMonthKeys(subject!, fromKey);
                continue;
            }

            const from =
                first && monthKeyIndex(first) > startIndex
                    ? `${first.split('-')[0]}-${first.split('-')[1].padStart(2, '0')}-01`
                    : startDate.value;
            next[id] = defaultBillingMonths(from, sessionMonthSpan.value).map(
                (m) => monthKey(m.y, m.m),
            );
        }

        applyCourseMonths(next);

        return;
    }

    if (pendingMonthKeys !== null) {
        selectedMonthKeys.value = pendingMonthKeys;
        pendingMonthKeys = null;

        return;
    }

    if (isGrade9PackageMode.value) {
        // 年繳方案：不自動勾月；只保留仍在「整年可勾範圍」內的勾選
        const pack = activeGrade9Package.value;
        if (!pack) {
            selectedMonthKeys.value = [];

            return;
        }
        const valid = new Set(
            packageSelectableMonths(startDate.value, pack).map((m) =>
                monthKey(m.y, m.m),
            ),
        );
        selectedMonthKeys.value = selectedMonthKeys.value.filter((key) =>
            valid.has(key),
        );

        return;
    }

    selectedMonthKeys.value = defaultBillingMonths(
        startDate.value,
        sessionMonthSpan.value,
    ).map((m) => monthKey(m.y, m.m));
};

const toggleBillingMonth = (key: string) => {
    const idx = selectedMonthKeys.value.indexOf(key);

    if (idx >= 0) {
        selectedMonthKeys.value = selectedMonthKeys.value.filter((k) => k !== key);
    } else {
        const next = [...selectedMonthKeys.value, key];
        const ym = parseMonthKey(key);
        const monthStart = ym ? `${ym.y}-${String(ym.m).padStart(2, '0')}-01` : '';

        // 年繳方案：下方月份只是上課／涵蓋月，不可改起算日，否則方案失效、試算會跟勾選月跑
        if (
            !isGrade9PackageMode.value &&
            monthStart !== '' &&
            startDate.value &&
            monthStart < startDate.value.slice(0, 7) + '-01'
        ) {
            pendingMonthKeys = next;
            startDate.value = monthStart;

            return;
        }

        selectedMonthKeys.value = next;
    }

    refillSessionDates();
};

const initSplitFromProps = () => {
    const source = splitSource();
    splitByCourse.value = source !== null;
    courseMonthKeys.value = {};
    pendingCourseMonths = source;

    if (source !== null) {
        pendingMonthKeys = null;
    }
};

const toggleCourseMonth = (courseId: number, key: string) => {
    const current = courseMonthKeys.value[courseId] ?? [];
    let next: string[];

    if (current.includes(key)) {
        next = current.filter((k) => k !== key);
    } else {
        next = [...current, key];
        const ym = parseMonthKey(key);
        const monthStart = ym ? `${ym.y}-${String(ym.m).padStart(2, '0')}-01` : '';

        // 同 toggleBillingMonth：年繳方案模式下勾月份不改起算日
        if (
            !isGrade9PackageMode.value &&
            monthStart !== '' &&
            startDate.value &&
            monthStart < startDate.value.slice(0, 7) + '-01'
        ) {
            pendingCourseMonths = { ...courseMonthKeys.value, [courseId]: next };
            startDate.value = monthStart;

            return;
        }
    }

    applyCourseMonths({ ...courseMonthKeys.value, [courseId]: next });
    refillSessionDates();
};

const setSplitByCourse = (on: boolean) => {
    if (on) {
        splitByCourse.value = true;
        applyCourseMonths(
            Object.fromEntries(
                selected.value.map((id) => [id, [...selectedMonthKeys.value]]),
            ),
        );
    } else {
        splitByCourse.value = false;
        courseMonthKeys.value = {};
    }

    refillSessionDates();
};

const onSplitToggle = (event: Event) => {
    setSplitByCourse(!!(event.target as HTMLInputElement | null)?.checked);
};

const calendarCourses = computed(() =>
    selected.value
        .map((id) => props.subjects.find((x) => x.id === id))
        .filter((s): s is Subject => !!s)
        .map((s) => ({
            id: s.id,
            name: s.name,
            weekdays: s.weekdays ?? [],
            color: s.color,
            start_date: s.start_date ?? null,
            end_date: s.end_date ?? null,
    })),
);

const subjectCardStyle = (s: Subject, isSelected: boolean) => {
    if (!isSelected) {
        return undefined;
    }

    return classroomCalendarSurface(s.color);
};

const subjectSwatchStyle = (s: Subject) => ({
    backgroundColor: normalizeClassroomHex(s.color),
});

const refillSessionDates = () => {
    if (!startDate.value) {
        sessions.value = [];

        return;
    }

    if (splitByCourse.value && !isGrade9PackageMode.value) {
        const ids = Object.keys(courseMonthKeys.value)
            .map(Number)
            .sort((a, b) => a - b);
        const sel = [...selected.value].sort((a, b) => a - b);

        if (ids.join(',') !== sel.join(',')) {
            applyCourseMonths(courseMonthKeys.value);
        }

        const merged: SessionEntry[] = [];

        for (const course of calendarCourses.value) {
            const months = (courseMonthKeys.value[course.id] ?? [])
                .map((key) => parseMonthKey(key))
                .filter((m): m is YearMonth => m !== null);

            if (months.length === 0) {
                continue;
            }

            merged.push(
                ...buildDefaultSessionEntries(
                    startDate.value,
                    [course],
                    sessionMonthSpan.value,
                    undefined,
                    { months },
                ),
            );
        }

        sessions.value = merged.sort(
            (a, b) => a.date.localeCompare(b.date) || a.course_id - b.course_id,
        );

        return;
    }

    // 使用者可全部取消月份；不要再自動補回預設
    if (selectedMonthKeys.value.length === 0) {
        sessions.value = [];

        return;
    }

    sessions.value = buildDefaultSessionEntries(
        startDate.value,
        calendarCourses.value,
        sessionMonthSpan.value,
        undefined,
        { months: selectedMonths.value },
    );
};

watch(
    () => props.student?.id,
    () => {
        selected.value = defaultCourseIds();
        payCycle.value = defaultPayCycle();

        if (props.student) {
            query.value =
                `${props.student.student_code ? `${props.student.student_code} ` : ''}${props.student.name}`.trim();
        }

        if (props.has_prior_payments && props.suggested_start_date) {
            startDate.value = props.suggested_start_date;
        }

        initSplitFromProps();
        syncSuggestedMonths();
        refillSessionDates();
    },
);

watch(
    () => [props.suggested_course_ids, props.suggested_pay_cycle] as const,
    () => {
        selected.value = defaultCourseIds();
        payCycle.value = defaultPayCycle();
        initSplitFromProps();
        syncSuggestedMonths();
        refillSessionDates();
    },
);

watch(
    () => [props.has_prior_payments, props.suggested_start_date] as const,
    ([hasPrior, suggested]) => {
        if (hasPrior && suggested) {
            startDate.value = suggested;
            syncSuggestedMonths();
        }
    },
);

watch([startDate, payCycle], () => {
    syncSuggestedMonths();
    refillSessionDates();
});

watch(isGrade9PackageMode, (active) => {
    if (active) {
        splitByCourse.value = false;
        courseMonthKeys.value = {};
        chargeMaterialMaster.value = false;
        chargeConsumableIds.value = [];
        materialHalfState.value = {};
        // 進入方案模式不自動勾月（編輯帶回的 pendingMonthKeys 除外）
        if (pendingMonthKeys === null) {
            selectedMonthKeys.value = [];
        }
        syncSuggestedMonths();
    }
});

watch(
    selected,
    () => {
        // 勾到自訂期別科目：切分科並帶入該期剩餘月份
        if (
            !isGrade9PackageMode.value &&
            startDate.value &&
            selected.value.some((id) => isCustomSubject(props.subjects.find((s) => s.id === id)))
        ) {
            splitByCourse.value = true;
            const startIndex = monthKeyIndex(startDate.value.slice(0, 7));
            applyCourseMonths(
                Object.fromEntries(
                    selected.value.map((id) => {
                        const subject = props.subjects.find((s) => s.id === id);
                        return [
                            id,
                            isCustomSubject(subject)
                                ? customRemainingMonthKeys(subject!, startIndex)
                                : (courseMonthKeys.value[id] ?? selectedMonthKeys.value),
                        ];
                    }),
                ),
            );
        }

        refillSessionDates();

        if (isGrade9PackageMode.value) {
            chargeMaterialMaster.value = false;
            chargeConsumableIds.value = [];
            materialHalfState.value = {};
            syncSuggestedMonths();
        } else {
            syncDefaultMaterialChecks();
        }
    },
);

if (props.student && props.edit) {
    pendingMonthKeys = [...props.edit.month_keys];
    const seeded: Record<string, { checked: boolean; amount: number }> = {};

    for (const row of props.edit.material_halves) {
        seeded[halfKey(row.course_id, row.period_year, row.period_half)] = {
            checked: true,
            amount: row.amount,
        };
    }

    materialHalfState.value = seeded;
}

if (props.student) {
    initSplitFromProps();
    syncSuggestedMonths();
    refillSessionDates();
    syncDefaultMaterialChecks();
    chargeMaterialMaster.value =
        Object.values(materialHalfState.value).some((v) => v.checked) ||
        chargeConsumableIds.value.length > 0;
}

let materialStatusReloadTimer: ReturnType<typeof setTimeout> | null = null;
watch(startDate, (value, oldValue) => {
    if (!props.student || !value || value === oldValue) {
        return;
    }

    if (materialStatusReloadTimer) {
        clearTimeout(materialStatusReloadTimer);
    }

    materialStatusReloadTimer = setTimeout(() => {
        router.get(
            '/student-payments/create',
            {
                student_id: props.student!.id,
                as_of: value,
                course_ids: selected.value,
                pay_cycle: payCycle.value,
                start_date: startDate.value || undefined,
                ...(isEmbed.value ? { embed: 1 } : {}),
                ...(props.edit
                    ? { edit_from: props.edit.from, edit_to: props.edit.to }
                    : {}),
            },
            {
                preserveState: true,
                preserveScroll: true,
                only: ['material_status'],
                replace: true,
            },
        );
    }, 300);
});

watch(
    () => props.material_status,
    () => {
        syncDefaultMaterialChecks();
    },
);

watch(selectedMonthKeys, () => {
    syncDefaultMaterialChecks();
});

const isEmbed = computed(() => !!props.embed);
const isRosterEdit = computed(() => !!props.roster_edit);

const form = useForm({
    course_ids: [] as number[],
    pay_cycle: 'quarterly' as 'monthly' | 'quarterly' | 'annual',
    sessions: [] as SessionEntry[],
    allowance: 0,
    start_date: '' as string | null,
    charge_material_course_ids: [] as number[],
    material_half_charges: [] as Array<{
        course_id: number;
        period_year: number;
        period_half: string;
        amount: number;
    }>,
    fee_discount_id: null as number | null,
    receipt_no: null as string | null,
    edit_from: props.edit?.from ?? null,
    edit_to: props.edit?.to ?? null,
    return_grade_level_id: props.return_grade_level_id ?? null,
    embed: !!props.embed,
    course_months: {} as Record<number, string[]>,
});

/**
 * 組合優惠：先比「本次勾選」命中科數（避免已報其他科觸發的通用雙科蓋過專屬組合），
 * 再比報名中命中、全報齊、組合較小。留白＝原價。
 */
const bundleByCourse = computed(() => {
    const selectedSet = new Set(selected.value);
    const enrolled = new Set(
        [...selected.value, ...(props.enrolled_course_ids ?? [])].filter(
            (id) =>
                props.subjects.find((s) => s.id === id)?.fee_plan_id != null,
        ),
    );

    type Qualified = {
        bundle: NonNullable<typeof props.bundles>[number];
        selectedMatched: number;
        matched: number;
        exact: boolean;
        size: number;
    };

    const qualified: Qualified[] = [];
    for (const bundle of props.bundles ?? []) {
        const matchedIds = bundle.course_ids.filter((id) => enrolled.has(id));
        const matched = matchedIds.length;
        if (matched < Math.max(1, bundle.min_courses)) {
            continue;
        }
        const selectedMatched = bundle.course_ids.filter((id) =>
            selectedSet.has(id),
        ).length;
        const size = bundle.course_ids.length;
        qualified.push({
            bundle,
            selectedMatched,
            matched,
            exact: matched === size,
            size,
        });
    }

    const coursePrice = (
        bundle: NonNullable<typeof props.bundles>[number],
        courseId: number,
    ): number | null | undefined => {
        const prices = bundle.course_prices ?? {};
        return prices[courseId] ?? prices[String(courseId)];
    };

    const out = new Map<number, { price: number; name: string }>();

    for (const courseId of selected.value) {
        const candidates = qualified.filter((row) =>
            row.bundle.course_ids.includes(courseId),
        );
        if (candidates.length === 0) {
            continue;
        }

        candidates.sort((a, b) => {
            if (a.selectedMatched !== b.selectedMatched) {
                return b.selectedMatched - a.selectedMatched;
            }
            if (a.matched !== b.matched) {
                return b.matched - a.matched;
            }
            if (a.exact !== b.exact) {
                return a.exact ? -1 : 1;
            }
            if (a.size !== b.size) {
                return a.size - b.size;
            }
            const orderA = a.bundle.sort_order ?? 0;
            const orderB = b.bundle.sort_order ?? 0;
            if (orderA !== orderB) {
                return orderA - orderB;
            }

            return a.bundle.id - b.bundle.id;
        });

        const best = candidates[0].bundle;
        const price = coursePrice(best, courseId);
        if (price === null || price === undefined) {
            continue;
        }
        out.set(courseId, { price, name: best.name });
    }

    return out;
});

const appliedBundle = (s: Subject) => {
    if (isCustomSubject(s)) {
        return null;
    }

    if (payCycle.value === 'monthly') {
return null;
}

    const bundle = bundleByCourse.value.get(s.id);

    return bundle && bundle.price < s.q_single ? bundle : null;
};

const appliedBundleNames = computed(() => [
    ...new Set(
        props.subjects
            .filter((s) => selected.value.includes(s.id))
            .map((s) => appliedBundle(s)?.name)
            .filter((name): name is string => !!name),
    ),
]);

/** 一個月單價（定價／優惠／組合優惠）；自訂期別為設定的每月價；年繳優惠顯示均攤月額 */
const unitPrice = (s: Subject) => {
    if (usesAnnualPreferential(s)) {
        const months = Math.max(1, courseBillingMonths(s.id).length);

        return Math.round(Number(s.annual_price ?? 0) / months);
    }

    if (isCustomSubject(s)) {
        const periods = (s.periods ?? []) as CustomPeriod[];
        const first = courseBillingMonths(s.id)[0];
        const period = first ? periodForMonth(periods, first.y, first.m) : null;
        const fallback = periods[0] ?? null;
        const row = period ?? fallback;
        if (!row) {
            return 0;
        }

        return priceForSubjectCount(row, feePlanSubjectCount(s));
    }

    if (payCycle.value === 'monthly') {
        return s.list;
    }

    return appliedBundle(s)?.price ?? s.q_single;
};

const sessionDates = computed(() => uniqueDatesFromSessions(sessions.value));
const isSplitMode = computed(
    () => splitByCourse.value && !isGrade9PackageMode.value,
);
/** 分科模式以各科勾選月份聯集為帳期（與後端一致，沒上課的月份也列出） */
const billingMonths = computed(() =>
    isSplitMode.value
        ? selectedMonths.value
        : monthsFromDates(sessionDates.value),
);
const monthCount = computed(() =>
    isGrade9PackageMode.value
        ? activePackageMonthCount.value || packageMonthBreakdown.value.length
        : billingMonths.value.length,
);
const courseBillingMonths = (courseId: number): YearMonth[] => {
    if (!isSplitMode.value) {
        return billingMonths.value;
    }

    return (courseMonthKeys.value[courseId] ?? [])
        .map((key) => parseMonthKey(key))
        .filter((m): m is YearMonth => m !== null);
};

const isCourseMonth = (courseId: number, y: number, m: number) =>
    !isSplitMode.value ||
    (courseMonthKeys.value[courseId] ?? []).includes(monthKey(y, m));

/** 按期：月價 × 勾選月數；年繳優惠則用年繳總額；5 月可折半 */
const blockTuition = (s: Subject) => {
    if (usesAnnualPreferential(s)) {
        return Number(s.annual_price ?? 0);
    }

    const monthly = unitPrice(s);
    const mayHalf = !!s.may_half_tuition;

    return courseBillingMonths(s.id).reduce((sum, month) => {
        const amount =
            mayHalf && month.m === 5 ? Math.round(monthly / 2) : monthly;

        return sum + amount;
    }, 0);
};

const countSessionsInMonth = (courseId: number, y: number, m: number) =>
    sessions.value.filter((entry) => {
        if (entry.course_id !== courseId) {
return false;
}

        const [ey, em] = entry.date.slice(0, 10).split('-').map(Number);

        return ey === y && em === m;
    }).length;

const lineTuitionForMonthExact = (s: Subject, y: number, m: number) => {
    if (usesAnnualPreferential(s) || isCustomSubject(s)) {
        // 年繳優惠／自訂期別：不依出席，該月金額為均攤或期別分配
        return customMonthAllocations(s).get(monthKey(y, m)) ?? 0;
    }

    const price = unitPrice(s);
    const attended = countSessionsInMonth(s.id, y, m);

    if (s.unit === 'session_block' || !isCourseMonth(s.id, y, m)) {
        return 0;
    }

    const exact = proratedMonthTuitionExact(
        price,
        attended,
        billingBaselineSessions(s.weekdays),
    );

    return !!s.may_half_tuition && m === 5 ? exact / 2 : exact;
};

const lineTuition = (s: Subject) => {
    if (usesAnnualPreferential(s) || isCustomSubject(s)) {
        return customTuition(s);
    }

    if (s.unit === 'session_block') {
        return blockTuition(s);
    }

    // 各月：該科精確值加總後再進位會與「多科合計再進位」不一致；
    // 單科小計仍用各月 round(精確值)，月合計另以多科加總後 round。
    return courseBillingMonths(s.id).reduce((sum, month) => {
        return sum + Math.round(lineTuitionForMonthExact(s, month.y, month.m));
    }, 0);
};

const isChargingConsumable = (courseId: number) =>
    chargeMaterialMaster.value && chargeConsumableIds.value.includes(courseId);

const toggleConsumable = (courseId: number) => {
    if (chargeConsumableIds.value.includes(courseId)) {
        chargeConsumableIds.value = chargeConsumableIds.value.filter(
            (id) => id !== courseId,
        );
    } else {
        chargeConsumableIds.value = [...chargeConsumableIds.value, courseId];
    }
};

const halfState = (courseId: number, year: number, half: string) => {
    const key = halfKey(courseId, year, half);

        return (
        materialHalfState.value[key] ?? {
            checked: false,
            amount: 0,
        }
    );
};

const setHalfChecked = (
    courseId: number,
    year: number,
    half: string,
    checked: boolean,
) => {
    const key = halfKey(courseId, year, half);
    const status = materialStatusByKey.value.get(key);

    if (checked && status && !status.can_charge) {
        return;
    }

    const current = halfState(courseId, year, half);
    materialManualKeys.value = new Set(materialManualKeys.value).add(key);
    materialHalfState.value = {
        ...materialHalfState.value,
        [key]: { ...current, checked },
    };
};

const setHalfAmount = (
    courseId: number,
    year: number,
    half: string,
    raw: string,
) => {
    const key = halfKey(courseId, year, half);
    const current = halfState(courseId, year, half);
    const amount = Math.max(0, Math.floor(Number(raw) || 0));
    materialHalfState.value = {
        ...materialHalfState.value,
        [key]: { ...current, amount },
    };
};

const toggleMaterialMaster = (event: Event) => {
    const input = event.target as HTMLInputElement | null;
    chargeMaterialMaster.value = !!input?.checked;
};

const onHalfCheckedChange = (
    courseId: number,
    year: number,
    half: string,
    event: Event,
) => {
    const input = event.target as HTMLInputElement | null;
    setHalfChecked(courseId, year, half, !!input?.checked);
};

const onHalfAmountInput = (
    courseId: number,
    year: number,
    half: string,
    value: string | number | null | undefined,
) => {
    setHalfAmount(courseId, year, half, String(value ?? ''));
};

const checkedHalfAmount = (courseId: number, period: HalfPeriod) => {
    const key = halfKey(courseId, period.year, period.half);
    const status = materialStatusByKey.value.get(key);

    if (status && !status.can_charge) {
        return 0;
    }

    const st = halfState(courseId, period.year, period.half);

    return st.checked ? Math.max(0, st.amount) : 0;
};

const courseHalfAmount = (courseId: number) => {
    if (!chargeMaterialMaster.value) {
        return 0;
    }

    return materialPeriods.value.reduce(
        (sum, period) => sum + checkedHalfAmount(courseId, period),
        0,
    );
};

/** 半年教材只掛在 1 月（H1）或 7 月（H2）；帳期沒勾該月則不掛 */
const halfTargetMonth = (period: HalfPeriod, courseId: number) => {
    const gateMonth = period.half === 'H1' ? 1 : 7;
    const months = courseBillingMonths(courseId);

    return (
        months.find(
            ({ y, m }) => y === period.year && m === gateMonth,
        ) ?? null
    );
};

const lineMaterial = (s: Subject) => {
    if (!s.material || !chargeMaterialMaster.value) {
return 0;
}

    if (s.material_unit === 'class_day') {
        if (!isChargingConsumable(s.id)) {
return 0;
}

    return countSessionsForCourse(sessions.value, s.id) * s.material;
    }

    return courseHalfAmount(s.id);
};

/** 半年教材只計入 1／7 月；耗材仍按月 */
const lineMaterialForMonth = (s: Subject, y: number, m: number) => {
    if (!s.material || !chargeMaterialMaster.value) {
return 0;
}

    if (s.material_unit === 'class_day') {
        if (!isChargingConsumable(s.id)) {
return 0;
}

        return countSessionsInMonth(s.id, y, m) * s.material;
    }

    if (billingMonths.value.length === 0) {
        return 0;
    }

    return materialPeriods.value.reduce((sum, period) => {
        const target = halfTargetMonth(period, s.id);

        if (!target || target.y !== y || target.m !== m) {
            return sum;
        }

        return sum + checkedHalfAmount(s.id, period);
    }, 0);
};

const materialHint = (s: Subject): string => {
    if (!s.material) {
        return '無教材／耗材';
    }

    if (s.material_unit === 'class_day') {
        return `耗材 ${s.material.toLocaleString()}/日｜${formatWeekdays(s.weekdays)}`;
    }

    const semi = semiAnnualMaterialFee(s.material);

    return `教材 ${s.material.toLocaleString()}（半年 ${semi.toLocaleString()}）`;
};

/** 有教材或耗材的已選科目（總覽區塊是否顯示） */
const hasMaterialSubjects = computed(() => {
    if (isGrade9PackageMode.value) {
        return false;
    }

    return selected.value.some((id) => {
        const s = props.subjects.find((x) => x.id === id);

        return !!(s && s.material > 0);
    });
});

/** 各科教材列（半年兩段） */
const materialTermCourses = computed(() => {
    if (isGrade9PackageMode.value || !chargeMaterialMaster.value) {
        return [] as Array<{
            id: number;
            name: string;
            annual: number;
            semi: number;
            halves: Array<{
                half: 'H1' | 'H2';
                periodYear: number;
                monthsLabel: string;
                periodLabel: string;
                locked: boolean;
                note: string | null;
                checked: boolean;
                amount: number;
            }>;
        }>;
    }

    const rows = [];

    for (const id of selected.value) {
        const s = props.subjects.find((x) => x.id === id);

        if (!s || !s.material || s.material_unit === 'class_day') {
            continue;
        }

        const semi = semiAnnualMaterialFee(s.material);
        const halves = materialPeriods.value.map(({ year, half }) => {
            const key = halfKey(id, year, half);
            const status = materialStatusByKey.value.get(key);
            const st = halfState(id, year, half);
            const gateOk = hasMaterialGateMonth({ year, half }, id);
            const locked = !!(status && !status.can_charge);

            return {
                half,
                periodYear: year,
                monthsLabel:
                    status?.months_label ?? (half === 'H1' ? '1–6' : '7–12'),
                periodLabel:
                    status?.period_label ??
                    `${year}${half === 'H1' ? '上半年' : '下半年'}`,
                locked,
                gateMissing: !gateOk,
                note: !gateOk
                    ? half === 'H1'
                        ? '需勾選 1 月才可收'
                        : '需勾選 7 月才可收'
                    : (status?.note ?? null),
                checked:
                    gateOk && st.checked && !locked,
                amount: st.amount > 0 ? st.amount : (status?.amount ?? semi),
            };
        });
        rows.push({
            id: s.id,
            name: s.name,
            annual: s.material,
            semi,
            halves,
        });
    }

    return rows;
});

/** 耗材列 */
const consumableRows = computed(() => {
    if (isGrade9PackageMode.value || !chargeMaterialMaster.value) {
        return [] as Array<{
            id: number;
            name: string;
            amountLabel: string;
            amount: number;
        }>;
    }

    const rows = [];

    for (const id of selected.value) {
        const s = props.subjects.find((x) => x.id === id);

        if (!s || !s.material || s.material_unit !== 'class_day') {
            continue;
        }

        const days = countSessionsForCourse(sessions.value, s.id);
        rows.push({
            id: s.id,
            name: s.name,
            amountLabel: `${s.material.toLocaleString()}/日 × ${days}天`,
            amount: days * s.material,
        });
    }

    return rows;
});

const materialHalfSummary = computed(() => {
    const rows: Array<{ label: string; amount: number }> = [];

    if (!chargeMaterialMaster.value) {
        return rows;
    }

    for (const course of materialTermCourses.value) {
        for (const half of course.halves) {
            if (!half.checked || half.locked) {
                continue;
            }

            rows.push({
                label: `${course.name}｜${half.periodLabel}`,
                amount: half.amount,
            });
        }
    }

    for (const row of consumableRows.value) {
        if (!isChargingConsumable(row.id)) {
            continue;
        }

        rows.push({ label: `${row.name}｜耗材`, amount: row.amount });
    }

    return rows;
});

const tuitionTotal = computed(() => {
    if (isGrade9PackageMode.value) {
        // 年繳方案應收＝方案總額（均攤顯示用收費設定期別，不依上課勾選月）
        return activeGrade9Package.value?.total
            ?? packageMonthBreakdown.value.reduce(
                (sum, row) => sum + row.tuition,
                0,
            );
    }

    // 與試算「各月金額」一致：每月先加總各科精確學費，再四捨五入後加總
    return monthBreakdown.value.reduce((sum, row) => sum + row.tuition, 0);
});

const materialTotal = computed(() => {
    if (isGrade9PackageMode.value) {
        return 0;
    }

    return selected.value.reduce((sum, id) => {
        const s = props.subjects.find((x) => x.id === id);

        return s ? sum + lineMaterial(s) : sum;
    }, 0);
});

const monthBreakdown = computed((): MonthBreakdownRow[] => {
    if (isGrade9PackageMode.value) {
        return packageMonthBreakdown.value;
    }

    const selectedSubjects = selected.value
        .map((id) => props.subjects.find((x) => x.id === id))
        .filter((s): s is Subject => !!s);

    // 按期科目：每月收滿額月價（不依出席比例）
    const blockByMonth = new Map<string, number>();

    for (const s of selectedSubjects.filter((x) => x.unit === 'session_block')) {
        const months = courseBillingMonths(s.id);
        const monthly = unitPrice(s);
        const mayHalf = !!s.may_half_tuition;
        months.forEach((month) => {
            const key = monthKey(month.y, month.m);
            const amount =
                mayHalf && month.m === 5 ? Math.round(monthly / 2) : monthly;
            blockByMonth.set(key, (blockByMonth.get(key) ?? 0) + amount);
        });
    }

    return billingMonths.value.map((month) => {
        const exactTuition = selectedSubjects
            .filter((s) => s.unit !== 'session_block')
            .reduce(
                (sum, s) => sum + lineTuitionForMonthExact(s, month.y, month.m),
                0,
            );
        let tuition = Math.round(exactTuition);
        tuition += blockByMonth.get(monthKey(month.y, month.m)) ?? 0;

        const material = selectedSubjects.reduce(
            (sum, s) => sum + lineMaterialForMonth(s, month.y, month.m),
            0,
        );

        const courses: MonthCourseLine[] = selectedSubjects
            .map((s) => {
                const courseTuition =
                    s.unit === 'session_block'
                        ? isCourseMonth(s.id, month.y, month.m)
                            ? !!s.may_half_tuition && month.m === 5
                                ? Math.round(unitPrice(s) / 2)
                                : unitPrice(s)
                            : 0
                        : Math.round(
                              lineTuitionForMonthExact(s, month.y, month.m),
                          );
                const courseMaterial = lineMaterialForMonth(
                    s,
                    month.y,
                    month.m,
                );

                return {
                    id: s.id,
                    name: shortCourseLabel(s.name),
                    tuition: courseTuition,
                    material: courseMaterial,
                    subtotal: courseTuition + courseMaterial,
                };
            })
            .filter((row) => row.tuition > 0 || row.material > 0);

        const materialHalfHint =
            material > 0 &&
            selectedSubjects.some(
                (s) =>
                    s.material > 0 &&
                    s.material_unit !== 'class_day' &&
                    courseHalfAmount(s.id) > 0,
            )
                ? '含半年教材'
                : null;

        return {
            y: month.y,
            m: month.m,
            label: `${month.y}/${month.m}`,
            tuition,
            material,
            subtotal: tuition + material,
            courses,
            prorateHints: [],
            materialHalfHint,
        };
    });
});

/** 折讓上限＝學費（教材不折） */
const effectiveAllowance = computed(() =>
    Math.min(
        tuitionTotal.value,
        Math.max(0, Number(allowance.value || 0)),
    ),
);

const grandTotal = computed(() =>
    Math.max(
        0,
        tuitionTotal.value + materialTotal.value - effectiveAllowance.value,
    ),
);

const rosterFee = computed(() =>
    props.roster_fee != null && props.roster_fee >= 0
        ? Number(props.roster_fee)
        : null,
);

/** 從繳費名單「確認收款」進來：自動用折讓對齊名單金額（編輯名單模式不鎖死） */
const syncAllowanceToRosterFee = () => {
    if (isRosterEdit.value) {
        return;
    }
    const target = rosterFee.value;
    if (target === null || selectedDiscountId.value !== null) {
        return;
    }

    const subtotal = tuitionTotal.value + materialTotal.value;
    if (subtotal <= 0) {
        return;
    }

    // 名單較低：用學費折讓補齊；名單較高：無法自動加價，維持 0 折讓
    const needed = Math.max(0, subtotal - target);
    allowance.value = Math.min(tuitionTotal.value, needed);
};

watch(
    [rosterFee, tuitionTotal, materialTotal, selectedDiscountId, isRosterEdit],
    () => {
        syncAllowanceToRosterFee();
    },
    { immediate: true },
);

const feeDiscounts = computed(() => props.fee_discounts ?? []);

const selectedDiscount = computed(() =>
    feeDiscounts.value.find((d) => d.id === selectedDiscountId.value) ?? null,
);

/** 優惠只套用學費，不含教材／耗材 */
const computeDiscountAllowance = (discount: {
    type: 'amount' | 'percent';
    value: number;
}) => {
    const tuition = tuitionTotal.value;

    if (tuition <= 0 || discount.value <= 0) {
        return 0;
    }

    if (discount.type === 'percent') {
        const pct = Math.min(100, Math.max(0, discount.value));

        return Math.min(tuition, Math.round((tuition * pct) / 100));
    }

    return Math.min(tuition, discount.value);
};

const applySelectedDiscount = () => {
    const discount = selectedDiscount.value;

    if (!discount) {
        return;
    }

    allowance.value = computeDiscountAllowance(discount);
};

watch([selectedDiscountId, tuitionTotal, materialTotal], () => {
    if (selectedDiscountId.value !== null) {
        applySelectedDiscount();
    }
});

const onDiscountChange = (raw: string) => {
    if (raw === '' || raw === '0') {
        selectedDiscountId.value = null;

        return;
    }

    selectedDiscountId.value = Number(raw);
    applySelectedDiscount();
};

const onAllowanceManualInput = () => {
    // 手動改折讓時取消優惠選取，避免％數被覆蓋後仍顯示舊優惠
    selectedDiscountId.value = null;
};

const toggleSubject = (id: number) => {
    if (!props.subjects.find((subject) => subject.id === id)?.fee_plan_id) {
        return;
    }

    if (selected.value.includes(id)) {
        selected.value = selected.value.filter((x) => x !== id);
    } else {
        selected.value = [...selected.value, id];
    }

    syncDefaultMaterialChecks();
};

const search = async (q: string) => {
    searchError.value = '';

    if (q.trim() === '') {
        results.value = [];
        open.value = false;

        return;
    }

    abortController?.abort();
    abortController = new AbortController();
    loading.value = true;

    try {
        const res = await fetch(
            `/student-payments/search?q=${encodeURIComponent(q.trim())}`,
            {
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                credentials: 'same-origin',
                signal: abortController.signal,
            },
        );

        if (!res.ok) {
            throw new Error('搜尋失敗');
        }

        const data = (await res.json()) as { students: StudentOption[] };
        results.value = data.students ?? [];
        open.value = true;
    } catch (e) {
        if ((e as Error).name === 'AbortError') {
            return;
        }

        searchError.value = '搜尋失敗，請再試一次。';
        results.value = [];
    } finally {
        loading.value = false;
    }
};

watch(query, (value) => {
    if (props.student) {
        const label =
            `${props.student.student_code ? `${props.student.student_code} ` : ''}${props.student.name}`.trim();

        if (value === label) {
            return;
        }
    }

    if (timer) {
        clearTimeout(timer);
    }

    timer = setTimeout(() => {
        void search(value);
    }, 250);
});

const selectStudent = (student: StudentOption) => {
    open.value = false;
    query.value =
        `${student.student_code ? `${student.student_code} ` : ''}${student.name}`.trim();
    router.get(
        '/student-payments/create',
        { student_id: student.id },
        { preserveState: false, replace: true },
    );
};

const clearStudent = () => {
    query.value = '';
    results.value = [];
    open.value = false;
    const gradeId = props.student?.grade_level_id ?? null;
    router.get(
        '/student-payments/create',
        gradeId ? { grade_level_id: gradeId } : {},
        { preserveState: false, replace: true },
    );
};

const gradeFilterValue = ref(props.grade_filter ? String(props.grade_filter) : '');
const gradeListQuery = ref('');

watch(
    () => props.grade_filter,
    (value) => {
        gradeFilterValue.value = value ? String(value) : '';
    },
);

const onGradeFilterChange = () => {
    gradeListQuery.value = '';
    router.get(
        '/student-payments/create',
        gradeFilterValue.value ? { grade_level_id: Number(gradeFilterValue.value) } : {},
        { preserveState: true, preserveScroll: true, replace: true },
    );
};

const filteredGradeStudents = computed(() => {
    const keyword = gradeListQuery.value.trim();
    const list = props.grade_students ?? [];

    if (keyword === '') {
        return list;
    }

    return list.filter(
        (s) => s.name.includes(keyword) || (s.student_code ?? '').includes(keyword),
    );
});

const submit = () => {
    if (!props.student) {
        return;
    }

    form.course_ids = [...selected.value];
    form.pay_cycle = payCycle.value;
    form.sessions = [...sessions.value];
    form.allowance = Number(allowance.value || 0);
    form.start_date = startDate.value || null;

    if (isGrade9PackageMode.value || !chargeMaterialMaster.value) {
        form.charge_material_course_ids = [];
        form.material_half_charges = [];
    } else {
        form.charge_material_course_ids = chargeConsumableIds.value.filter((id) =>
            selected.value.includes(id),
        );
        const charges: Array<{
            course_id: number;
            period_year: number;
            period_half: string;
            amount: number;
        }> = [];

        for (const course of materialTermCourses.value) {
            for (const half of course.halves) {
                if (
                    !half.checked ||
                    half.locked ||
                    half.gateMissing ||
                    half.amount <= 0
                ) {
                    continue;
                }

                charges.push({
                    course_id: course.id,
                    period_year: half.periodYear,
                    period_half: half.half,
                    amount: half.amount,
                });
            }
        }

        form.material_half_charges = charges;
    }

    form.fee_discount_id = selectedDiscountId.value;
    const trimmedReceipt = receiptNo.value.trim();
    form.receipt_no = trimmedReceipt === '' ? null : trimmedReceipt;
    form.course_months = isSplitMode.value
        ? Object.fromEntries(
              selected.value.map((id) => [id, courseMonthKeys.value[id] ?? []]),
          )
        : isGrade9PackageMode.value
          ? Object.fromEntries(
                selected.value.map((id) => [id, [...selectedMonthKeys.value]]),
            )
          : {};
    form.embed = isEmbed.value;

    // 名單編輯：存回繳費名單，不開帳；成功後通知父視窗關閉並重整名單
    if (isRosterEdit.value && props.roster_period) {
        const months = billingMonths.value;
        const last = months[months.length - 1] ?? null;
        const monthMap =
            Object.keys(form.course_months).length > 0
                ? form.course_months
                : Object.fromEntries(
                      selected.value.map((id) => [
                          id,
                          months.map((m) => `${m.y}-${m.m}`),
                      ]),
                  );

        router.post(
            '/payment-lists/fee-override',
            {
                student_id: props.student.id,
                start_year: props.roster_period.start_year,
                start_month: props.roster_period.start_month,
                end_year: last?.y ?? props.roster_period.start_year,
                end_month: last?.m ?? props.roster_period.start_month,
                fee: grandTotal.value,
                original_fee: rosterFee.value ?? grandTotal.value,
                allowance: Number(allowance.value || 0),
                fee_discount_id: selectedDiscountId.value,
                note: '',
                pay_cycle: payCycle.value,
                course_ids: [...selected.value],
                course_months: monthMap,
                material_half_charges: form.material_half_charges,
                embed: 1,
                period_start: `${props.roster_period.start_year}-${String(props.roster_period.start_month).padStart(2, '0')}`,
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    notifyEmbedParentSaved('已儲存到繳費名單');
                },
            },
        );

        return;
    }

    form.post(`/student-payments/${props.student.id}/quote`, {
        preserveScroll: true,
    });
};

const notifyEmbedParentSaved = (fallbackMessage?: string) => {
    if (!isEmbed.value || typeof window === 'undefined') {
        return;
    }
    if (window.parent === window) {
        return;
    }
    window.parent.postMessage(
        {
            type: 'km999:student-payment-saved',
            student_id: props.student?.id ?? null,
            message:
                (page.props.flash as { success?: string } | undefined)?.success ??
                fallbackMessage ??
                (isRosterEdit.value ? '已儲存到繳費名單' : '已確認收款'),
        },
        window.location.origin,
    );
};

// embed 模式儘早藏側欄，避免 iframe 先閃出完整 App 殼
if (typeof document !== 'undefined' && props.embed) {
    document.documentElement.classList.add('payment-embed');
    document.body.classList.add('payment-embed');
}

onMounted(() => {
    if (isEmbed.value) {
        document.documentElement.classList.add('payment-embed');
        document.body.classList.add('payment-embed');
    }
    if (props.embed_saved) {
        notifyEmbedParentSaved();
    }
});

onBeforeUnmount(() => {
    document.documentElement.classList.remove('payment-embed');
    document.body.classList.remove('payment-embed');
    if (timer) {
        clearTimeout(timer);
    }

    if (materialStatusReloadTimer) {
        clearTimeout(materialStatusReloadTimer);
    }

    abortController?.abort();
});

defineOptions({
    layout: {
        breadcrumbs: [
            { title: '學生收款', href: '/student-payments' },
            { title: '新增收款', href: '/student-payments/create' },
        ],
    },
});
</script>

<template>
    <Head
        :title="
            isRosterEdit ? '編輯名單' : isEditMode ? '編輯收款' : '新增收款'
        "
    />

    <div
        class="page-shell w-full text-base [&_.text-xs]:text-sm [&_.text-sm]:text-base"
        :class="
            isEmbed
                ? 'flex h-full min-h-0 flex-col overflow-hidden px-3 py-3 sm:px-4'
                : ''
        "
    >
        <div v-if="!isEmbed" class="mb-2">
            <Link
                :href="editBackHref"
                class="text-base text-primary underline-offset-4 hover:underline"
            >
                {{
                    isEditMode
                        ? '← 返回收款明細'
                        : return_grade_level_id
                          ? '← 返回年級名單'
                          : '← 返回明細紀錄'
                }}
            </Link>
        </div>

        <PageHeader
            v-if="!isEmbed"
            :title="
                isEditMode
                    ? `編輯收款｜${editContext?.period_label}`
                    : '新增收款／報名計價'
            "
            :description="
                isEditMode
                    ? '可重新選擇科目、繳別、月份、教材與優惠；儲存後會取代原本這一期的收款紀錄（收款日與收款人保留）。'
                    : '選擇學生、科目與帳期月份後，右側試算確認金額即可收款。'
            "
        />

        <div
            v-if="isEditMode"
            class="mb-4 rounded-md border border-amber-300 bg-amber-50 px-4 py-3 text-sm font-medium text-amber-800 dark:border-amber-800 dark:bg-amber-950/30 dark:text-amber-200"
        >
            正在編輯 {{ editContext?.period_label }} 的收款。起算日預設為該期第一個月的 1 號，若原本是月中入班請調整起算日。
        </div>

        <InputError :message="(page.props.errors as Record<string, string>)?.edit" />

        <div
            v-if="successMessage"
            class="mb-4 rounded-md border border-green-200 bg-green-50 px-4 py-3 text-sm font-medium text-green-700"
        >
            {{ successMessage }}
        </div>

        <div
            class="mb-4 shrink-0 rounded-xl border border-sidebar-border/70 bg-card p-4"
        >
            <div class="relative grid gap-2">
                <Label for="student_q">學生</Label>
                <div class="flex flex-col gap-2 sm:flex-row sm:items-center">
                    <Input
                        id="student_q"
                        v-model="query"
                        type="search"
                        autocomplete="off"
                        class="h-11 flex-1"
                        placeholder="輸入學號或姓名"
                        @focus="open = results.length > 0"
                        @keydown.escape="open = false"
                    />
                    <Button
                        v-if="student"
                        type="button"
                        variant="outline"
                        class="h-11 shrink-0"
                        @click="clearStudent"
                    >
                        清除
                    </Button>
                    <Button
                        v-if="student"
                        type="button"
                        variant="secondary"
                        class="h-11 shrink-0"
                        as-child
                    >
                        <Link :href="`/student-payments/${student.id}`"
                            >收款明細</Link
                        >
                    </Button>
                </div>
                <p v-if="loading" class="text-xs text-muted-foreground">
                    搜尋中…
                </p>
                <p v-else-if="searchError" class="text-xs text-destructive">
                    {{ searchError }}
                </p>
                <p v-else-if="student" class="text-xs text-muted-foreground">
                    已選：{{ student.student_code ?? '—' }} {{ student.name }}
                    <span v-if="student.grade_name"
                        >｜{{ student.grade_name }}</span
                    >
                    <span v-if="student.academic_year_name"
                        >｜{{ student.academic_year_name }}</span
                    >
                </p>
                <p v-else class="text-xs text-muted-foreground">
                    輸入後從清單選擇學生，科目會依年級自動帶入。
                </p>

                <div
                    v-if="open && results.length > 0"
                    class="absolute top-full z-20 mt-1 w-full overflow-hidden rounded-md border bg-popover shadow-md sm:max-w-xl"
                >
                    <button
                        v-for="s in results"
                        :key="s.id"
                        type="button"
                        class="flex w-full items-start gap-3 border-b px-3 py-2.5 text-left text-sm last:border-b-0 hover:bg-accent"
                        @click="selectStudent(s)"
                    >
                        <span class="min-w-0 flex-1">
                            <span class="block font-medium">{{ s.name }}</span>
                            <span class="block text-xs text-muted-foreground">
                                {{ s.student_code ?? '無學號' }}
                                <span v-if="s.grade_name"
                                    >｜{{ s.grade_name }}</span
                                >
                            </span>
                        </span>
                    </button>
                </div>
            </div>
        </div>

        <template v-if="!student">
            <div class="rounded-xl border border-sidebar-border/70 bg-card p-4">
                <div class="flex flex-col gap-3 sm:flex-row sm:items-end">
                    <div class="grid gap-2 sm:w-48">
                        <Label for="grade_filter">依年級選學生</Label>
                        <select
                            id="grade_filter"
                            v-model="gradeFilterValue"
                            class="h-11 rounded-md border bg-background px-3"
                            @change="onGradeFilterChange"
                        >
                            <option value="">請選擇年級</option>
                            <option v-for="g in grade_levels ?? []" :key="g.id" :value="String(g.id)">
                                {{ g.name }}
                            </option>
                        </select>
                    </div>
                    <div v-if="grade_filter" class="grid flex-1 gap-2">
                        <Label for="grade_list_q">在此年級中搜尋</Label>
                        <Input
                            id="grade_list_q"
                            v-model="gradeListQuery"
                            class="h-11"
                            placeholder="學號或姓名"
                        />
                    </div>
                </div>

                <p
                    v-if="!grade_filter"
                    class="mt-6 rounded-lg border border-dashed p-8 text-center text-muted-foreground"
                >
                    請在上方搜尋學生，或選擇年級後從清單直接新增收款。
                </p>

                <template v-else>
                    <p class="mt-4 text-sm text-muted-foreground">
                        共 {{ filteredGradeStudents.length }} 位學生（不含已畢業）
                    </p>
                    <div class="mt-2 overflow-hidden rounded-lg border">
                        <div
                            v-for="s in filteredGradeStudents"
                            :key="s.id"
                            class="flex flex-wrap items-center gap-3 border-b px-3 py-2.5 last:border-b-0"
                        >
                            <div class="min-w-0 flex-1">
                                <div class="font-medium">
                                    <span class="font-mono">{{ s.student_code ?? '無學號' }}</span>
                                    {{ s.name }}
                                    <span
                                        v-if="s.status !== 'active'"
                                        :class="studentStatusPillClass(s.status)"
                                        class="ml-1 align-middle"
                                    >
                                        {{ studentStatusLabel(s.status) }}
                                    </span>
                                </div>
                                <div class="text-sm text-muted-foreground">
                                    {{ s.paid_through ? `已繳至 ${s.paid_through}` : '尚無收款紀錄' }}
                                </div>
                            </div>
                            <Button variant="outline" size="sm" as-child>
                                <Link :href="`/student-payments/${s.id}`">收款明細</Link>
                            </Button>
                            <Button size="sm" as-child>
                                <Link :href="`/student-payments/create?student_id=${s.id}&return_grade=${grade_filter}`">新增收款</Link>
                            </Button>
                        </div>
                        <p
                            v-if="filteredGradeStudents.length === 0"
                            class="p-8 text-center text-muted-foreground"
                        >
                            此年級沒有符合的學生。
                        </p>
                    </div>
                </template>
            </div>
        </template>

        <template v-else>
            <div
                :class="
                    isEmbed
                        ? 'flex min-h-0 flex-1 flex-col overflow-hidden'
                        : ''
                "
            >
            <div
                v-for="(w, i) in warnings"
                :key="i"
                class="mb-4 shrink-0 rounded-md border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800"
            >
                {{ w }}
            </div>

            <div
                class="grid gap-5"
                :class="
                    isEmbed
                        ? 'min-h-0 flex-1 grid-cols-[minmax(0,1fr)_20rem] grid-rows-[minmax(0,1fr)] items-stretch overflow-hidden'
                        : 'items-start xl:grid-cols-[minmax(0,1fr)_22rem]'
                "
            >
                <div
                    class="min-w-0 space-y-4"
                    :class="
                        isEmbed
                            ? 'h-full min-h-0 overflow-y-auto overscroll-contain pr-1'
                            : ''
                    "
                >
                    <div class="rounded-xl border border-sidebar-border/70 p-4">
                        <h2 class="text-lg font-semibold">科目</h2>
                        <p
                            v-if="subjects.length === 0"
                            class="mt-3 text-base text-muted-foreground"
                        >
                            尚無可報名課目。請確認學生年級與收費設定的適用課目。
                        </p>
                        <div
                            v-else
                            class="mt-3 grid gap-2"
                            :class="
                                isEmbed
                                    ? 'grid-cols-2'
                                    : 'sm:grid-cols-2 xl:grid-cols-3'
                            "
                        >
                            <div
                                v-for="s in subjects"
                                :key="s.id"
                                role="button"
                                tabindex="0"
                                class="rounded-lg border px-3 py-2 text-left text-sm transition"
                                :class="[
                                    selected.includes(s.id)
                                        ? ''
                                        : 'hover:border-primary/40',
                                    s.fee_plan_id === null
                                        ? 'cursor-not-allowed opacity-50'
                                        : 'cursor-pointer',
                                ]"
                                :style="
                                    subjectCardStyle(s, selected.includes(s.id))
                                "
                                :aria-disabled="s.fee_plan_id === null"
                                @click="toggleSubject(s.id)"
                                @keydown.enter.prevent="toggleSubject(s.id)"
                                @keydown.space.prevent="toggleSubject(s.id)"
                            >
                                <div
                                    class="flex items-center gap-2 font-medium"
                                >
                                    <span
                                        class="inline-block size-2.5 shrink-0 rounded-sm border border-black/10"
                                        :style="subjectSwatchStyle(s)"
                                    />
                                    {{ s.name }}
                                </div>
                                <div class="text-xs text-muted-foreground">
                                    <span v-if="s.group_name">{{
                                        s.group_name
                                    }}</span>
                                    <span v-else>尚未設定適用價目</span>
                                    <span v-if="s.weekdays?.length"
                                        >｜{{
                                            formatWeekdays(s.weekdays)
                                        }}</span
                                    >
                                </div>
                                <div class="text-xs text-muted-foreground">
                                    <template v-if="isCustomSubject(s)">
                                        自訂期別｜{{ customPeriodsLabel(s) }}
                                    </template>
                                    <template v-else>
                                        定價 {{ s.list.toLocaleString() }}/月｜季繳
                                        {{ s.q_single.toLocaleString() }}/月
                                    </template>
                                    <span
                                        v-if="appliedBundle(s)"
                                        class="text-emerald-700"
                                        >（{{ appliedBundle(s)!.name }}
                                        {{
                                            appliedBundle(s)!.price.toLocaleString()
                                        }}）</span
                                    >｜{{ materialHint(s) }}
                                </div>
                            </div>
                        </div>
                        <InputError :message="form.errors.course_ids" />
                    </div>

                    <div class="rounded-xl border border-sidebar-border/70 p-4">
                        <h2 class="text-base font-semibold">繳別</h2>
                        <div class="mt-3 flex flex-wrap gap-2">
                            <button
                                v-for="opt in [
                                    { v: 'monthly', t: '月繳（定價）' },
                                    { v: 'quarterly', t: '季繳' },
                                    { v: 'annual', t: '年繳' },
                                ]"
                                :key="opt.v"
                                type="button"
                                class="rounded-md border px-3 py-1.5 text-sm"
                                :class="
                                    payCycle === opt.v
                                        ? 'border-primary bg-primary text-primary-foreground'
                                        : ''
                                "
                                @click="payCycle = opt.v as typeof payCycle"
                            >
                                {{ opt.t }}
                            </button>
                        </div>

                        <div
                            v-if="grade9Package?.eligible && grade9Packages.length"
                            class="mt-4 rounded-lg border border-emerald-300/70 bg-emerald-50/60 p-3"
                        >
                            <p class="text-sm font-medium text-emerald-950">
                                年繳方案（收費設定）
                            </p>
                            <p
                                v-if="annualIntent"
                                class="mt-1 rounded-md border border-emerald-200/80 bg-white/70 px-2.5 py-1.5 text-sm text-emerald-950"
                            >
                                轉檔已登記：{{
                                    annualIntent.is_annual
                                        ? (annualIntent.package_label ??
                                          '年繳方案')
                                        : '不年繳'
                                }}
                                <template
                                    v-if="
                                        annualIntent.is_annual &&
                                        annualIntent.package_total
                                    "
                                >
                                    （總額 ${{
                                        annualIntent.package_total.toLocaleString()
                                    }}）
                                </template>
                                <template
                                    v-if="
                                        !annualIntent.is_annual &&
                                        annualIntent.pay_cycle
                                    "
                                >
                                    （{{
                                        annualIntent.pay_cycle === 'monthly'
                                            ? '月繳'
                                            : annualIntent.pay_cycle ===
                                                'annual'
                                              ? '年繳'
                                              : '季繳'
                                    }}{{
                                        annualIntent.course_months?.length
                                            ? ` ${annualIntent.course_months.length} 個月`
                                            : ''
                                    }}）
                                </template>
                                <template
                                    v-if="
                                        annualIntent.is_annual &&
                                        annualIntent.deposit != null &&
                                        annualIntent.deposit > 0
                                    "
                                >
                                    ｜訂金 ${{
                                        annualIntent.deposit.toLocaleString()
                                    }}
                                </template>
                                <template
                                    v-if="annualIntent.next_fee != null"
                                >
                                    ｜建議下次應收 ${{
                                        annualIntent.next_fee.toLocaleString()
                                    }}
                                </template>
                                <span
                                    v-if="annualIntent.note"
                                    class="block text-xs text-emerald-900/80"
                                    >{{ annualIntent.note }}</span
                                >
                            </p>
                            <p class="mt-1 text-sm text-emerald-900/85">
                                來自收費設定的「年繳方案」。年繳、起算月＝方案起始月、科目剛好符合時套用總額（含教材）。
                            </p>
                            <p
                                v-if="!canApplyGrade9Package"
                                class="mt-2 text-sm text-emerald-900/80"
                            >
                                續繳起算非 7
                                月，無法套用此方案（請改用季繳／月繳）。
                            </p>
                            <ul class="mt-3 space-y-2">
                                <li
                                    v-for="pack in grade9Packages"
                                    :key="pack.code"
                                    class="rounded-md border border-emerald-200/80 bg-white/70 px-3 py-2"
                                >
                                    <div
                                        class="flex flex-wrap items-center justify-between gap-2"
                                    >
                                        <div>
                                            <p
                                                class="text-sm font-medium text-emerald-950"
                                            >
                                                {{ pack.label }}
                                            </p>
                                            <p
                                                class="text-xs text-emerald-900/80"
                                            >
                                                總額
                                                {{
                                                    pack.total.toLocaleString()
                                                }}
                                            </p>
                                        </div>
                                        <button
                                            v-if="
                                                activeGrade9Package?.code !==
                                                    pack.code &&
                                                canApplyGrade9Package
                                            "
                                            type="button"
                                            class="rounded-md border border-emerald-700/40 bg-emerald-700 px-3 py-1.5 text-sm font-medium text-white hover:bg-emerald-800"
                                            @click="
                                                applyGrade9Package(pack.code)
                                            "
                                        >
                                            套用
                                        </button>
                                        <span
                                            v-else-if="
                                                activeGrade9Package?.code ===
                                                pack.code
                                            "
                                            class="text-sm font-medium text-emerald-800"
                                        >
                                            已套用
                                        </span>
                                    </div>
                                </li>
                            </ul>
                        </div>
                    </div>

                    <div class="rounded-xl border border-sidebar-border/70 p-4">
                        <div class="grid gap-2 sm:grid-cols-2 sm:items-end">
                            <div v-if="!hasPriorPayments" class="grid gap-2">
                                <Label for="start_date">入班／起算日</Label>
                                <Input
                                    id="start_date"
                                    v-model="startDate"
                                    type="date"
                                    class="h-10"
                                />
                                <InputError :message="form.errors.start_date" />
                            </div>
                            <div v-else class="grid gap-1">
                                <p class="text-sm font-medium">帳期起算</p>
                                <p
                                    class="text-sm font-medium tabular-nums text-foreground"
                                >
                                    {{ startDate }}
                                </p>
                                <InputError :message="form.errors.start_date" />
                            </div>
                        </div>

                        <div class="mt-4 grid gap-2">
                            <Label>帳期月份</Label>
                            <p
                                v-if="isGrade9PackageMode"
                                class="text-xs text-muted-foreground"
                            >
                                {{
                                    activeGrade9Package?.label ??
                                    '年繳方案'
                                }}：應收總額
                                {{
                                    (
                                        activeGrade9Package?.total ?? 120000
                                    ).toLocaleString()
                                }}
                                ，試算均攤至收費期
                                {{ activePackageMonthsLabel }}（{{
                                    activePackageMonthCount || 6
                                }}
                                期）。下方帳期月份是上課／涵蓋月，可勾整年，不影響年繳應收。
                            </p>
                            <label
                                v-if="!isGrade9PackageMode && selected.length > 1"
                                class="inline-flex w-fit cursor-pointer items-center gap-2 text-sm"
                            >
                                <input
                                    type="checkbox"
                                    class="size-3.5 accent-[var(--brand-green)]"
                                    :checked="splitByCourse"
                                    @change="onSplitToggle"
                                />
                                各科分開勾月份（科目繳到的月份不同時使用）
                            </label>
                            <div v-if="isSplitMode" class="grid gap-3">
                                <div
                                    v-for="course in calendarCourses"
                                    :key="`months-${course.id}`"
                                    class="grid gap-1.5"
                                >
                                    <p
                                        class="inline-flex items-center gap-1.5 text-sm font-medium"
                                    >
                                        <span
                                            class="size-2.5 rounded-full"
                                            :style="{
                                                backgroundColor:
                                                    normalizeClassroomHex(
                                                        course.color,
                                                    ),
                                            }"
                                        />
                                        {{ course.name }}
                                        <span
                                            class="text-xs font-normal text-muted-foreground"
                                            >{{
                                                (courseMonthKeys[course.id] ?? []).length
                                            }}
                                            個月</span
                                        >
                                    </p>
                                    <div class="flex flex-wrap gap-2">
                                        <label
                                            v-for="opt in monthCheckboxOptions"
                                            :key="`${course.id}-${opt.key}`"
                                            class="inline-flex cursor-pointer items-center gap-1.5 rounded-md border px-2.5 py-1.5 text-sm"
                                            :class="
                                                (courseMonthKeys[course.id] ?? []).includes(opt.key)
                                                    ? 'border-primary bg-primary/10 text-foreground'
                                                    : 'border-border text-muted-foreground'
                                            "
                                        >
                                            <input
                                                type="checkbox"
                                                class="size-3.5 rounded border"
                                                :checked="
                                                    (courseMonthKeys[course.id] ?? []).includes(opt.key)
                                                "
                                                @change="
                                                    toggleCourseMonth(course.id, opt.key)
                                                "
                                            />
                                            {{ opt.yearLabel }}
                                        </label>
                                    </div>
                                </div>
                            </div>
                            <div v-else class="flex flex-wrap gap-2">
                                <label
                                    v-for="opt in monthCheckboxOptions"
                                    :key="opt.key"
                                    class="inline-flex items-center gap-1.5 rounded-md border px-2.5 py-1.5 text-sm"
                                    :class="[
                                        selectedMonthKeys.includes(opt.key)
                                            ? 'border-primary bg-primary/10 text-foreground'
                                            : 'border-border text-muted-foreground',
                                        'cursor-pointer',
                                    ]"
                                >
                                    <input
                                        type="checkbox"
                                        class="size-3.5 rounded border"
                                        :checked="
                                            selectedMonthKeys.includes(opt.key)
                                        "
                                        @change="toggleBillingMonth(opt.key)"
                                    />
                                    {{ opt.yearLabel }}
                                </label>
                            </div>
                        </div>

                        <div
                            v-if="hasMaterialSubjects"
                            class="mt-4 rounded-xl border border-amber-300/80 bg-amber-50/50 p-4"
                        >
                            <label
                                class="flex cursor-pointer items-center gap-3"
                            >
                                <input
                                    type="checkbox"
                                    class="size-4 shrink-0 accent-[var(--brand-green)]"
                                    :checked="chargeMaterialMaster"
                                    @change="toggleMaterialMaster"
                                />
                                <span>
                                    <span
                                        class="text-lg font-semibold text-amber-950"
                                        >教材費</span
                                    >
                                    <span
                                        class="mt-0.5 block text-sm text-amber-900/80"
                                    >
                                        僅在帳期勾選 1 月或 7 月時自動收取該半年教材（金額＝年費一半）；其他月份不收。
                                    </span>
                                </span>
                            </label>

                            <div
                                v-if="chargeMaterialMaster"
                                class="mt-3 space-y-3"
                            >
                                <div
                                    v-for="course in materialTermCourses"
                                    :key="`term-${course.id}`"
                                    class="rounded-lg border border-amber-200/80 bg-background px-3 py-2.5"
                                >
                                    <div
                                        class="flex flex-wrap items-baseline justify-between gap-2"
                                    >
                                        <p class="font-medium">
                                            {{ course.name }}
                                        </p>
                                        <p
                                            class="text-sm text-muted-foreground"
                                        >
                                            年費
                                            {{
                                                course.annual.toLocaleString()
                                            }}｜半年預設
                                            {{ course.semi.toLocaleString() }}
                                        </p>
                                    </div>
                                    <ul class="mt-2 space-y-2">
                                        <li
                                            v-for="half in course.halves"
                                            :key="`${course.id}-${half.periodYear}-${half.half}`"
                                            class="flex flex-wrap items-center gap-3 rounded-md border border-border/70 px-2.5 py-2"
                                            :class="
                                                half.locked
                                                    ? 'opacity-70'
                                                    : ''
                                            "
                                        >
                                            <label
                                                class="inline-flex min-w-[7rem] cursor-pointer items-center gap-2 text-sm"
                                                :class="
                                                    half.locked ||
                                                    half.gateMissing
                                                        ? 'cursor-not-allowed'
                                                        : ''
                                                "
                                            >
                                                <input
                                                    type="checkbox"
                                                    class="size-3.5 accent-[var(--brand-green)]"
                                                    :checked="half.checked"
                                                    :disabled="
                                                        half.locked ||
                                                        half.gateMissing
                                                    "
                                                    @change="
                                                        onHalfCheckedChange(
                                                            course.id,
                                                            half.periodYear,
                                                            half.half,
                                                            $event,
                                                        )
                                                    "
                                                />
                                                {{ half.periodYear }}／{{
                                                    half.monthsLabel
                                                }}
                                                月
                                            </label>
                                    <span
                                                v-if="half.note"
                                                class="text-xs text-muted-foreground"
                                                >{{ half.note }}</span
                                            >
                                            <Input
                                                type="number"
                                                min="0"
                                                step="1"
                                                class="h-9 w-28 tabular-nums"
                                                :disabled="
                                                    half.locked || !half.checked
                                                "
                                                :model-value="half.amount"
                                                @update:model-value="
                                                    onHalfAmountInput(
                                                        course.id,
                                                        half.periodYear,
                                                        half.half,
                                                        $event,
                                                    )
                                                "
                                            />
                                            <span
                                                class="text-xs text-muted-foreground"
                                            >
                                                <template v-if="half.locked">{{
                                                    half.note
                                                }}</template>
                                                <template v-else>{{
                                                    half.periodLabel
                                                }}</template>
                                            </span>
                                </li>
                            </ul>
                        </div>

                                <div
                                    v-for="row in consumableRows"
                                    :key="`day-${row.id}`"
                                    class="rounded-lg border border-amber-200/80 bg-background px-3 py-2.5"
                                >
                                    <label
                                        class="flex cursor-pointer items-start gap-3"
                                    >
                                        <input
                                            type="checkbox"
                                            class="mt-1 size-4 shrink-0 accent-[var(--brand-green)]"
                                            :checked="
                                                isChargingConsumable(row.id)
                                            "
                                            @change="toggleConsumable(row.id)"
                                        />
                                        <span class="min-w-0 flex-1">
                                            <span
                                                class="flex flex-wrap items-baseline justify-between gap-2"
                                            >
                                                <span class="font-medium">{{
                                                    row.name
                                                }}</span>
                                                <span
                                                    class="tabular-nums font-semibold text-primary"
                                                >
                                                    {{
                                                        isChargingConsumable(
                                                            row.id,
                                                        )
                                                            ? row.amount.toLocaleString()
                                                            : '—'
                                                    }}
                                                </span>
                                            </span>
                                            <span
                                                class="mt-0.5 block text-sm text-muted-foreground"
                                            >
                                                耗材｜{{ row.amountLabel }}
                                            </span>
                                        </span>
                                    </label>
                                </div>
                            </div>
                            <InputError
                                :message="
                                    form.errors.material_half_charges ||
                                    form.errors.charge_material_course_ids
                                "
                            />
                        </div>

                        <InputError :message="form.errors.sessions" />
                        <InputError :message="form.errors['sessions.0.date']" />
                        <InputError
                            :message="form.errors['sessions.0.course_id']"
                        />
                    </div>
                </div>

                <aside
                    :class="
                        isEmbed
                            ? 'flex h-full min-h-0 flex-col overflow-hidden'
                            : 'xl:sticky xl:top-20 xl:self-start'
                    "
                >
                    <div
                        class="rounded-xl border border-primary/25 bg-accent/40 p-5 shadow-sm"
                        :class="
                            isEmbed
                                ? 'flex min-h-0 flex-1 flex-col overflow-y-auto overscroll-contain'
                                : 'xl:max-h-[calc(100vh-6rem)] xl:overflow-y-auto'
                        "
                    >
                        <h2 class="text-lg font-semibold text-primary">
                            試算
                        </h2>
                        <p
                            v-if="isGrade9PackageMode && activeGrade9Package"
                            class="mt-2 rounded-md border border-emerald-200 bg-emerald-50/80 px-3 py-2 text-sm text-emerald-950"
                        >
                            {{ activeGrade9Package.label }}：應收
                            {{
                                activeGrade9Package.total.toLocaleString()
                            }}（含教材），均攤顯示
                            {{ activePackageMonthCount || 6 }} 期（{{
                                activePackageMonthsLabel
                            }}）；上課月份已勾
                            {{ selectedMonthKeys.length }} 個月（不影響應收）；各科該月＝當月合計 ÷
                            {{ selected.length }} 科。
                        </p>
                        <dl class="mt-3 space-y-2.5 text-base">
                            <div
                                v-if="!isGrade9PackageMode"
                                class="flex justify-between gap-2"
                            >
                                <dt class="text-muted-foreground">多科優惠</dt>
                                <dd class="text-right">
                                    {{
                                        appliedBundleNames.length
                                            ? appliedBundleNames.join('、')
                                            : payCycle === 'monthly'
                                              ? '月繳不適用'
                                              : '無'
                                    }}
                                </dd>
                            </div>
                            <div class="flex justify-between gap-2">
                                <dt class="text-muted-foreground">
                                    {{
                                        isGrade9PackageMode
                                            ? '收費期數'
                                            : '帳期月數'
                                    }}
                                </dt>
                                <dd>{{ monthCount }} 個月</dd>
                            </div>
                            <div
                                v-if="isGrade9PackageMode"
                                class="flex justify-between gap-2"
                            >
                                <dt class="text-muted-foreground">上課月份</dt>
                                <dd>{{ selectedMonthKeys.length }} 個月</dd>
                            </div>
                            <div
                                v-if="monthBreakdown.length"
                                class="space-y-2 border-t pt-2"
                            >
                                <dt class="font-medium text-foreground">
                                    {{
                                        isGrade9PackageMode
                                            ? '收費期均攤'
                                            : '各月金額'
                                    }}
                                </dt>
                                <dd>
                                    <ul class="space-y-2">
                                        <li
                                            v-for="row in monthBreakdown"
                                            :key="`${row.y}-${row.m}`"
                                            class="rounded-lg border border-sidebar-border/60 bg-background/70 px-3 py-2"
                                        >
                                            <div
                                                class="flex items-center justify-between gap-2 font-medium"
                                            >
                                                <span>{{ row.label }}</span>
                                                <span
                                                    class="tabular-nums text-primary"
                                                >
                                                    {{
                                                        row.subtotal.toLocaleString()
                                                    }}
                                                </span>
                            </div>
                                            <div
                                                class="mt-1 flex justify-between gap-2 text-sm text-muted-foreground"
                                            >
                                                <span
                                                    >學費
                                                    {{
                                                        row.tuition.toLocaleString()
                                                    }}</span
                                                >
                                                <span
                                                    >教材／耗材
                                                    {{
                                                        row.material.toLocaleString()
                                                    }}</span
                                                >
                                            </div>
                                            <ul
                                                v-if="row.courses.length"
                                                class="mt-1.5 space-y-1.5 border-t border-dashed border-sidebar-border/50 pt-1.5 text-sm"
                                            >
                                                <li
                                                    v-for="course in row.courses"
                                                    :key="`${row.y}-${row.m}-${course.id}`"
                                                    class="space-y-0.5"
                                                >
                                                    <div
                                                        class="flex items-baseline justify-between gap-2"
                                                    >
                                                        <span
                                                            class="min-w-0 truncate text-foreground"
                                                            >{{
                                                                course.name
                                                            }}</span
                                                        >
                                                        <span
                                                            class="shrink-0 tabular-nums font-medium text-foreground"
                                                        >
                                                            {{
                                                                course.subtotal.toLocaleString()
                                                            }}
                                                        </span>
                                                    </div>
                                                    <div
                                                        class="flex flex-wrap justify-between gap-x-3 gap-y-0.5 text-xs text-muted-foreground"
                                                    >
                                                        <span
                                                            >學費
                                                            {{
                                                                course.tuition.toLocaleString()
                                                            }}</span
                                                        >
                                                        <span
                                                            >教材
                                                            {{
                                                                course.material.toLocaleString()
                                                            }}</span
                                                        >
                                                    </div>
                                                </li>
                                            </ul>
                                        </li>
                                    </ul>
                                </dd>
                            </div>
                            <div class="flex justify-between gap-2 border-t pt-2">
                                <dt class="text-muted-foreground">學費小計</dt>
                                <dd class="tabular-nums">
                                    {{ tuitionTotal.toLocaleString() }}
                                </dd>
                            </div>
                            <div class="flex justify-between gap-2">
                                <dt class="text-muted-foreground">
                                    教材／耗材
                                </dt>
                                <dd class="tabular-nums font-medium">
                                    {{ materialTotal.toLocaleString() }}
                                </dd>
                            </div>
                            <ul
                                v-if="materialHalfSummary.length"
                                class="space-y-1 rounded-md border border-dashed border-amber-200/80 bg-amber-50/40 px-2.5 py-2 text-sm"
                            >
                                <li
                                    v-for="row in materialHalfSummary"
                                    :key="row.label"
                                    class="flex justify-between gap-2"
                                >
                                    <span class="min-w-0 truncate">✓ {{
                                        row.label
                                    }}</span>
                                    <span class="shrink-0 tabular-nums">{{
                                        row.amount.toLocaleString()
                                    }}</span>
                                </li>
                            </ul>
                            <div class="grid gap-1 border-t pt-2">
                                <Label for="fee_discount">優惠</Label>
                                <select
                                    id="fee_discount"
                                    class="h-11 rounded-md border px-3 text-base"
                                    :value="selectedDiscountId ?? ''"
                                    @change="
                                        onDiscountChange(
                                            ($event.target as HTMLSelectElement)
                                                .value,
                                        )
                                    "
                                >
                                    <option value="">不使用優惠</option>
                                    <option
                                        v-for="d in feeDiscounts"
                                        :key="d.id"
                                        :value="d.id"
                                    >
                                        {{ d.label }}
                                    </option>
                                </select>
                                <p
                                    v-if="feeDiscounts.length === 0"
                                    class="text-xs text-muted-foreground"
                                >
                                    尚無可用優惠（可至設定管理 → 優惠設定新增）
                                </p>
                                <InputError
                                    :message="form.errors.fee_discount_id"
                                />
                            </div>
                            <div class="grid gap-1">
                                <Label for="allowance">折讓金額</Label>
                                <Input
                                    id="allowance"
                                    v-model.number="allowance"
                                    type="number"
                                    min="0"
                                    class="h-11 text-base"
                                    @input="onAllowanceManualInput"
                                />
                                <p
                                    v-if="selectedDiscount"
                                    class="text-xs text-muted-foreground"
                                >
                                    已套用「{{ selectedDiscount.label }}」（只折學費，不含教材）
                                </p>
                                <p
                                    v-else
                                    class="text-xs text-muted-foreground"
                                >
                                    優惠折扣只套用學費，不含教材／耗材。
                                </p>
                            </div>
                            <div class="grid gap-1.5 border-t pt-2">
                                <Label for="receipt_no">單據編號</Label>
                                <Input
                                    id="receipt_no"
                                    v-model="receiptNo"
                                    type="text"
                                    maxlength="20"
                                    placeholder="選填／手動輸入"
                                    class="h-11 font-mono text-base"
                                />
                                <InputError :message="form.errors.receipt_no" />
                            </div>
                            <div
                                class="flex justify-between gap-2 border-t pt-2 text-lg font-semibold"
                            >
                                <dt>應收合計</dt>
                                <dd class="tabular-nums text-primary">
                                    {{ grandTotal.toLocaleString() }}
                                </dd>
                            </div>
                            <p
                                v-if="rosterFee !== null"
                                class="text-xs"
                                :class="
                                    grandTotal === rosterFee
                                        ? 'text-emerald-700'
                                        : 'text-amber-700'
                                "
                            >
                                繳費名單金額：{{ rosterFee.toLocaleString() }}
                                <template v-if="grandTotal === rosterFee">
                                    （已對齊）
                                </template>
                                <template v-else>
                                    （與目前試算差
                                    {{
                                        Math.abs(
                                            grandTotal - rosterFee,
                                        ).toLocaleString()
                                    }}，請檢查科目／月份）
                                </template>
                            </p>
                        </dl>
                        <p class="mt-3 text-sm text-muted-foreground">
                            學費依勾選月份計算；教材費請在左側勾選。
                        </p>
                        <Button
                            class="mt-4 h-11 w-full text-base"
                            type="button"
                            :disabled="
                                form.processing ||
                                selected.length === 0 ||
                                (isGrade9PackageMode
                                    ? selectedMonthKeys.length === 0
                                    : sessions.length === 0)
                            "
                            @click="submit"
                        >
                            {{
                                isEditMode
                                    ? '儲存修改'
                                    : isRosterEdit
                                      ? '儲存到名單'
                                      : '確認收款'
                            }}
                        </Button>
                        <InputError class="mt-2" :message="form.errors.sessions" />
                        <p
                            v-if="isRosterEdit"
                            class="mt-2 text-sm text-muted-foreground"
                        >
                            只更新繳費名單／繳費條（科目、月份、金額），不會確認收款。
                        </p>
                        <p v-else class="mt-2 text-sm text-muted-foreground">
                            <Link
                                :href="`/student-payments/${student.id}`"
                                class="underline"
                                >收款明細</Link
                            >
                            查看。
                        </p>
                    </div>
                </aside>
            </div>
            </div>
        </template>
    </div>
</template>
