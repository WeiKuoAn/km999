<?php

namespace App\Http\Controllers;

use App\Models\AcademicYear;
use App\Models\Attendance;
use App\Models\Classroom;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\GradeLevel;
use App\Models\Reconciliation;
use App\Models\Student;
use App\Models\StudentCourseDrop;
use App\Models\StudentPromotionLog;
use App\Models\User;
use App\Support\CourseTuition;
use App\Support\EnrollmentTuitionSync;
use App\Support\MakeupAttendanceNote;
use App\Support\StudentCodeGenerator;
use App\Support\StudentImport;
use App\Support\WeekdayDates;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class StudentController extends Controller
{
    public function index(Request $request): Response
    {
        $validated = $request->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'in:active,paused,graduated'],
        ]);

        $name = trim((string) ($validated['name'] ?? ''));
        $status = $validated['status'] ?? '';

        $user = auth()->user();
        $teacherId = $user?->teacher?->id;

        $query = Student::query();
        if ($user?->role === User::ROLE_TEACHER) {
            if ($teacherId === null) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereHas('enrollments.classroom', fn ($q) => $q->where('teacher_id', $teacherId));
            }
        }

        if ($name !== '') {
            $query->where(function ($q) use ($name) {
                $q->where('name', 'like', '%'.$name.'%')
                    ->orWhere('student_code', 'like', '%'.$name.'%');
            });
        }
        if ($status !== '') {
            $query->where('status', $status);
        }

        $currentYear = AcademicYear::query()->where('is_current', true)->first()
            ?? AcademicYear::query()->orderByDesc('year_code')->first();

        return Inertia::render('Students/Index', [
            'students' => $query
                ->with(['gradeLevel:id,name,code'])
                ->latest('id')
                ->paginate(50)
                ->through(function (Student $student): array {
                    return [
                        'id' => $student->id,
                        'student_code' => $student->student_code,
                        'name' => $student->name,
                        'grade_name' => $student->gradeLevel?->name,
                        'phone' => $student->phone,
                        'parent_name' => $student->parent_name,
                        'parent_phone' => $student->parent_phone,
                        'status' => $student->status,
                    ];
                })
                ->withQueryString(),
            'filters' => [
                'name' => $name,
                'status' => $status,
            ],
            'importMeta' => [
                'currentAcademicYear' => $currentYear !== null
                    ? [
                        'year_code' => $currentYear->year_code,
                        'name' => $currentYear->displayName(),
                    ]
                    : null,
                'gradeNames' => GradeLevel::query()
                    ->where('is_active', true)
                    ->orderBy('sort_order')
                    ->orderBy('code')
                    ->pluck('name')
                    ->values()
                    ->all(),
            ],
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('Students/Create', [
            'academicYears' => $this->academicYearOptions(),
            'gradeLevels' => $this->gradeLevelOptions(),
            'defaultAcademicYearId' => AcademicYear::query()->where('is_current', true)->value('id'),
        ]);
    }

    public function nextCode(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'academic_year_id' => ['required', 'integer', 'exists:academic_years,id'],
            'grade_level_id' => ['required', 'integer', 'exists:grade_levels,id'],
        ]);

        $year = AcademicYear::query()->findOrFail($validated['academic_year_id']);
        $grade = GradeLevel::query()->findOrFail($validated['grade_level_id']);

        return response()->json([
            'student_code' => StudentCodeGenerator::previewNext($year, $grade),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate(array_merge([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:32'],
            'graduate_school' => ['nullable', 'string', 'max:255'],
            'current_school' => ['nullable', 'string', 'max:255'],
            'class_name' => ['nullable', 'string', 'max:64'],
            'id_number' => ['nullable', 'string', 'max:32'],
            'gender' => ['nullable', 'string', 'max:16', 'in:男,女'],
            'status' => ['required', 'in:active,paused,graduated'],
            'note' => ['nullable', 'string'],
            'academic_year_id' => ['required', 'integer', 'exists:academic_years,id'],
            'grade_level_id' => ['required', 'integer', 'exists:grade_levels,id'],
        ], $this->studentContactRules()));

        $validated = $this->prepareStudentPayload($validated);

        $year = AcademicYear::query()->findOrFail($validated['academic_year_id']);
        $grade = GradeLevel::query()->findOrFail($validated['grade_level_id']);

        DB::transaction(function () use ($validated, $year, $grade): void {
            $validated['student_code'] = StudentCodeGenerator::allocate($year, $grade);
            $validated['school_segment'] = null;
            Student::query()->create($validated);
        });

        return to_route('students.index');
    }

    public function importTemplate(): StreamedResponse
    {
        return StudentImport::templateResponse();
    }

    public function import(Request $request): RedirectResponse
    {
        $request->validate([
            'file' => [
                'required',
                'file',
                'max:20480',
                'extensions:xlsx,xls,csv,txt',
            ],
        ], [
            'file.required' => '請選擇要上傳的 Excel 檔。',
            'file.extensions' => '請上傳 .xlsx、.xls 或 .csv 檔。',
            'file.max' => '檔案請勿超過 20MB。',
        ]);

        $result = StudentImport::import($request->file('file'));

        $parts = [];
        if ($result['created'] > 0) {
            $parts[] = "新增 {$result['created']} 人";
        }
        if (($result['updated'] ?? 0) > 0) {
            $parts[] = "更新 {$result['updated']} 人";
        }
        if ($parts === []) {
            $parts[] = '無新增或更新';
        }
        $message = '匯入完成：'.implode('，', $parts);
        if ($result['skipped'] > 0) {
            $message .= "，略過 {$result['skipped']} 列";
        }
        $message .= '。';

        return to_route('students.index')
            ->with('success', $message)
            ->with('import_errors', $result['errors'])
            ->with('open_import', $result['errors'] !== []);
    }

    public function edit(Student $student): Response
    {
        $this->authorizeTeacherCanViewStudent($student);

        return Inertia::render('Students/Edit', [
            'student' => [
                'id' => $student->id,
                'student_code' => $student->student_code,
                'name' => $student->name,
                'phone' => $student->phone,
                'parent_phones' => $this->parentPhonesForForm($student),
                'siblings' => $this->siblingsForForm($student),
                'graduate_school' => $student->graduate_school,
                'current_school' => $student->current_school,
                'class_name' => $student->class_name,
                'id_number' => $student->id_number,
                'address_city' => $student->address_city,
                'address_district' => $student->address_district,
                'address_zip' => $student->address_zip,
                'address_detail' => $student->address_detail
                    ?? (($student->address_city || $student->address_district) ? null : $student->address),
                'gender' => $student->gender,
                'status' => $student->status,
                'note' => $student->note,
                'academic_year_id' => $student->academic_year_id,
                'grade_level_id' => $student->grade_level_id,
            ],
            'academicYears' => $this->academicYearOptions(),
            'gradeLevels' => $this->gradeLevelOptions(),
        ]);
    }

    public function update(Request $request, Student $student): RedirectResponse
    {
        $this->authorizeTeacherCanViewStudent($student);

        $validated = $request->validate(array_merge([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:32'],
            'graduate_school' => ['nullable', 'string', 'max:255'],
            'current_school' => ['nullable', 'string', 'max:255'],
            'class_name' => ['nullable', 'string', 'max:64'],
            'id_number' => ['nullable', 'string', 'max:32'],
            'gender' => ['nullable', 'string', 'max:16', 'in:男,女'],
            'status' => ['required', 'in:active,paused,graduated'],
            'note' => ['nullable', 'string'],
            'academic_year_id' => ['nullable', 'integer', 'exists:academic_years,id'],
            'grade_level_id' => ['nullable', 'integer', 'exists:grade_levels,id'],
        ], $this->studentContactRules()));

        $validated = $this->prepareStudentPayload($validated);

        DB::transaction(function () use ($student, $validated): void {
            // 已有學號者不重編號；僅補齊尚未有學號的舊資料
            if ($student->student_code === null
                && ! empty($validated['academic_year_id'])
                && ! empty($validated['grade_level_id'])
            ) {
                $year = AcademicYear::query()->findOrFail($validated['academic_year_id']);
                $grade = GradeLevel::query()->findOrFail($validated['grade_level_id']);
                $validated['student_code'] = StudentCodeGenerator::allocate($year, $grade);
            }

            $validated['school_segment'] = null;
            $student->update($validated);
        });

        return to_route('students.edit', $student)->with('success', '已更新成功！');
    }

    public function destroy(Student $student): RedirectResponse
    {
        $this->authorizeTeacherCanViewStudent($student);

        // 帳務列已有學號／姓名快照，刪學生只會清空關聯，營收／訂金仍保留。
        $student->delete();

        return to_route('students.index')->with('success', '已刪除學生（相關收款紀錄已保留）。');
    }

    public function payments(Student $student): Response
    {
        $this->authorizeTeacherCanViewStudent($student);

        $student->loadMissing('gradeLevel:id,name,sort_order,code');

        $rows = Reconciliation::query()
            ->where('student_id', $student->id)
            ->with([
                'classroom.gradeLevel:id,name,sort_order,code',
                'classroom.course.courseCategory:id,name',
                'course.courseCategory:id,name',
                'settledByUser:id,name',
            ])
            ->orderByDesc('billing_year')
            ->orderByDesc('billing_month')
            ->orderByDesc('id')
            ->get();

        $timeline = $this->paymentGradeTimeline($student);

        /** @var array<string, array{grade_key:string, grade_name:string, grade_sort:int, courses:array<string, array{course_id:int|null, course_name:string, course_category_name:string, periods:list<array<string, mixed>>, expected_total:int, paid_total:int}>, expected_total:int, paid_total:int}> $gradeGroups */
        $gradeGroups = [];

        foreach ($rows as $row) {
            $grade = $this->resolvePaymentGrade($row, $timeline, $student);
            $gradeKey = $grade['key'];
            $courseId = $row->course_id !== null
                ? (int) $row->course_id
                : ($row->classroom?->course_id !== null ? (int) $row->classroom->course_id : null);
            $courseName = $row->course?->name ?? $row->classroom?->course?->name ?? '未分科目';
            $categoryName = $row->course?->courseCategory?->name
                ?? $row->classroom?->course?->courseCategory?->name
                ?? '';
            $courseKey = ($courseId !== null ? 'c'.$courseId : 'n').'|'.$courseName;

            if (! isset($gradeGroups[$gradeKey])) {
                $gradeGroups[$gradeKey] = [
                    'grade_key' => $gradeKey,
                    'grade_name' => $grade['name'],
                    'grade_sort' => $grade['sort'],
                    'courses' => [],
                    'expected_total' => 0,
                    'paid_total' => 0,
                ];
            }

            if (! isset($gradeGroups[$gradeKey]['courses'][$courseKey])) {
                $gradeGroups[$gradeKey]['courses'][$courseKey] = [
                    'course_id' => $courseId,
                    'course_name' => $courseName,
                    'course_category_name' => $categoryName,
                    'periods' => [],
                    'expected_total' => 0,
                    'paid_total' => 0,
                ];
            }

            $expected = (int) $row->expected_amount;
            $paid = (int) $row->paid_amount;
            $period = [
                'id' => $row->id,
                'billing_year' => (int) $row->billing_year,
                'billing_month' => (int) $row->billing_month,
                'classroom_name' => $row->classroom?->name ?? '-',
                'expected_amount' => $expected,
                'paid_amount' => $paid,
                'paid_date' => $row->paid_date?->toDateString(),
                'status' => $row->status,
                'settled_by_name' => $row->settledByUser?->name ?? '-',
                'note' => $row->note,
            ];

            $gradeGroups[$gradeKey]['courses'][$courseKey]['periods'][] = $period;
            $gradeGroups[$gradeKey]['courses'][$courseKey]['expected_total'] += $expected;
            $gradeGroups[$gradeKey]['courses'][$courseKey]['paid_total'] += $paid;
            $gradeGroups[$gradeKey]['expected_total'] += $expected;
            $gradeGroups[$gradeKey]['paid_total'] += $paid;
        }

        $groups = collect($gradeGroups)
            ->map(function (array $grade): array {
                $courses = collect($grade['courses'])
                    ->sortBy([
                        fn (array $course): string => $course['course_category_name'] === '' ? '～' : $course['course_category_name'],
                        fn (array $course): string => $course['course_name'],
                    ])
                    ->values()
                    ->all();

                return [
                    'grade_key' => $grade['grade_key'],
                    'grade_name' => $grade['grade_name'],
                    'grade_sort' => $grade['grade_sort'],
                    'expected_total' => $grade['expected_total'],
                    'paid_total' => $grade['paid_total'],
                    'courses' => $courses,
                ];
            })
            // 年級由高到低（國三→國一），同層科目下帳期已依新→舊取出
            ->sortByDesc('grade_sort')
            ->values()
            ->all();

        return Inertia::render('Students/Payments', [
            'student' => [
                'id' => $student->id,
                'name' => $student->name,
                'grade_name' => $student->gradeLevel?->name,
            ],
            'groups' => $groups,
        ]);
    }

    /**
     * 依轉檔紀錄建立年級時段；無紀錄則整段為目前年級。
     *
     * @return list<array{start:?Carbon, end:?Carbon, grade_id:?int, grade_name:string, grade_sort:int}>
     */
    private function paymentGradeTimeline(Student $student): array
    {
        if (! Schema::hasTable('student_promotion_logs')) {
            return [[
                'start' => null,
                'end' => null,
                'grade_id' => $student->grade_level_id !== null ? (int) $student->grade_level_id : null,
                'grade_name' => $student->gradeLevel?->name ?? '未分年級',
                'grade_sort' => (int) ($student->gradeLevel?->sort_order ?? $student->gradeLevel?->code ?? 0),
            ]];
        }

        $logs = StudentPromotionLog::query()
            ->where('student_id', $student->id)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        if ($logs->isEmpty()) {
            return [[
                'start' => null,
                'end' => null,
                'grade_id' => $student->grade_level_id !== null ? (int) $student->grade_level_id : null,
                'grade_name' => $student->gradeLevel?->name ?? '未分年級',
                'grade_sort' => (int) ($student->gradeLevel?->sort_order ?? $student->gradeLevel?->code ?? 0),
            ]];
        }

        $gradeIds = $logs
            ->flatMap(fn (StudentPromotionLog $log): array => array_filter([
                $log->from_grade_level_id !== null ? (int) $log->from_grade_level_id : null,
                $log->to_grade_level_id !== null ? (int) $log->to_grade_level_id : null,
            ]))
            ->unique()
            ->values()
            ->all();
        $grades = GradeLevel::query()
            ->whereIn('id', $gradeIds)
            ->get(['id', 'name', 'sort_order', 'code'])
            ->keyBy('id');

        $segments = [];
        $gradeId = $logs->first()->from_grade_level_id !== null
            ? (int) $logs->first()->from_grade_level_id
            : null;
        $gradeName = $logs->first()->from_grade_name
            ?? $grades->get($gradeId)?->name
            ?? '未分年級';
        $gradeSort = (int) ($grades->get($gradeId)?->sort_order
            ?? $grades->get($gradeId)?->code
            ?? 0);
        $start = null;

        foreach ($logs as $log) {
            $segments[] = [
                'start' => $start,
                'end' => $log->created_at,
                'grade_id' => $gradeId,
                'grade_name' => $gradeName,
                'grade_sort' => $gradeSort,
            ];

            $gradeId = $log->to_grade_level_id !== null ? (int) $log->to_grade_level_id : null;
            $gradeName = $log->to_grade_name
                ?? ($log->action === 'graduate' ? '已畢業' : ($grades->get($gradeId)?->name ?? '未分年級'));
            $gradeSort = (int) ($grades->get($gradeId)?->sort_order
                ?? $grades->get($gradeId)?->code
                ?? ($log->action === 'graduate' ? 10000 : 0));
            $start = $log->created_at;
        }

        $segments[] = [
            'start' => $start,
            'end' => null,
            'grade_id' => $gradeId,
            'grade_name' => $gradeName,
            'grade_sort' => $gradeSort,
        ];

        return $segments;
    }

    /**
     * @param  list<array{start:?Carbon, end:?Carbon, grade_id:?int, grade_name:string, grade_sort:int}>  $timeline
     * @return array{key:string, name:string, sort:int}
     */
    private function resolvePaymentGrade(Reconciliation $row, array $timeline, Student $student): array
    {
        // 入帳快照優先：國二時收的帳，轉國三後仍歸國二
        $snapshotGrade = is_string($row->grade_name) ? trim($row->grade_name) : '';
        if ($snapshotGrade !== '') {
            $matched = GradeLevel::query()
                ->where('name', $snapshotGrade)
                ->orderBy('sort_order')
                ->first(['id', 'name', 'sort_order', 'code']);

            return [
                'key' => $matched !== null ? 'g'.$matched->id : 'n:'.$snapshotGrade,
                'name' => $snapshotGrade,
                'sort' => (int) ($matched?->sort_order ?? $matched?->code ?? 0),
            ];
        }

        $classroomGrade = $row->classroom?->gradeLevel;
        if ($classroomGrade !== null) {
            return [
                'key' => 'g'.$classroomGrade->id,
                'name' => $classroomGrade->name,
                'sort' => (int) ($classroomGrade->sort_order ?? $classroomGrade->code ?? 0),
            ];
        }

        $point = Carbon::create(
            (int) $row->billing_year,
            max(1, min(12, (int) $row->billing_month)),
            15,
            12,
            0,
            0,
        );

        foreach ($timeline as $segment) {
            $startOk = $segment['start'] === null || $point->greaterThanOrEqualTo($segment['start']);
            $endOk = $segment['end'] === null || $point->lessThan($segment['end']);
            if ($startOk && $endOk) {
                $id = $segment['grade_id'];

                return [
                    'key' => $id !== null ? 'g'.$id : 'n:'.$segment['grade_name'],
                    'name' => $segment['grade_name'],
                    'sort' => $segment['grade_sort'],
                ];
            }
        }

        return [
            'key' => $student->grade_level_id !== null ? 'g'.$student->grade_level_id : 'n',
            'name' => $student->gradeLevel?->name ?? '未分年級',
            'sort' => (int) ($student->gradeLevel?->sort_order ?? $student->gradeLevel?->code ?? 0),
        ];
    }

    public function attendanceRate(Request $request, Student $student): Response
    {
        $this->authorizeTeacherCanViewStudent($student);

        $today = Carbon::today();
        $validated = $request->validate([
            'year' => ['nullable', 'integer', 'between:2000,2100'],
            'month' => ['nullable', 'integer', 'between:1,12'],
        ]);
        $year = (int) ($validated['year'] ?? $today->year);
        $month = (int) ($validated['month'] ?? $today->month);

        $monthStart = Carbon::create($year, $month, 1)->startOfDay();
        $monthEnd = $monthStart->copy()->endOfMonth();

        $hasSchedulesTable = Schema::hasTable('classroom_schedules');
        $classroomsQuery = Classroom::query()
            ->whereHas('enrollments', fn ($q) => $q
                ->where('student_id', $student->id)
                ->where('status', 'active'))
            ->with([
                'course.courseCategory',
            ])
            ->orderBy('name');
        if ($hasSchedulesTable) {
            $classroomsQuery->with('schedules:id,classroom_id,weekday,start_time,end_time');
        }
        $classroomsQuery->with('extraSessionModels.students:id,name');

        $user = auth()->user();
        if ($user?->role === User::ROLE_TEACHER) {
            $teacherId = $user->teacher?->id;
            if ($teacherId === null) {
                $classroomsQuery->whereRaw('1=0');
            } else {
                $classroomsQuery->where('teacher_id', $teacherId);
            }
        }
        $classrooms = $classroomsQuery->get();

        $attendanceByClassroom = Attendance::query()
            ->where('student_id', $student->id)
            ->where(function ($q) use ($monthStart, $monthEnd): void {
                $q->whereDate('class_date', '>=', $monthStart->toDateString())
                    ->whereDate('class_date', '<=', $monthEnd->toDateString())
                    ->orWhere(function ($qq) use ($monthStart, $monthEnd): void {
                        $qq->where('status', 'makeup')
                            ->where('note', 'like', '補課日期:%')
                            ->whereRaw('STR_TO_DATE(REPLACE(note, "補課日期:", ""), "%Y-%m-%d") >= ?', [$monthStart->toDateString()])
                            ->whereRaw('STR_TO_DATE(REPLACE(note, "補課日期:", ""), "%Y-%m-%d") <= ?', [$monthEnd->toDateString()]);
                    });
            })
            ->get()
            ->groupBy('classroom_id');

        // 加課：歸帳到 makeup_for_classroom_id（沒有則記在實際點名班級）。
        $extraByClassroom = Attendance::query()
            ->where('student_id', $student->id)
            ->where('status', 'extra')
            ->whereDate('class_date', '>=', $monthStart->toDateString())
            ->whereDate('class_date', '<=', $monthEnd->toDateString())
            ->get()
            ->groupBy(fn ($r) => (int) ($r->makeup_for_classroom_id ?? $r->classroom_id));

        // 補課：歸帳到 makeup_for_classroom_id（補的是哪一門課），可能與實際點名班級不同。
        $makeupByClassroom = Attendance::query()
            ->where('student_id', $student->id)
            ->where('status', 'makeup')
            ->where(function ($q) use ($monthStart, $monthEnd): void {
                $q->whereDate('class_date', '>=', $monthStart->toDateString())
                    ->whereDate('class_date', '<=', $monthEnd->toDateString())
                    ->orWhere(function ($qq) use ($monthStart, $monthEnd): void {
                        $qq->where('note', 'like', '補課日期:%')
                            ->whereRaw('STR_TO_DATE(REPLACE(SUBSTRING_INDEX(note, " ", 1), "補課日期:", ""), "%Y-%m-%d") >= ?', [$monthStart->toDateString()])
                            ->whereRaw('STR_TO_DATE(REPLACE(SUBSTRING_INDEX(note, " ", 1), "補課日期:", ""), "%Y-%m-%d") <= ?', [$monthEnd->toDateString()]);
                    });
            })
            ->get()
            ->groupBy(fn ($r) => (int) ($r->makeup_for_classroom_id ?? $r->classroom_id));

        $rows = $classrooms->map(function (Classroom $classroom) use ($attendanceByClassroom, $extraByClassroom, $makeupByClassroom, $monthStart, $monthEnd, $hasSchedulesTable, $student): array {
            $weekdayList = $hasSchedulesTable
                ? $classroom->schedules->pluck('weekday')->filter()->map(fn ($d) => (int) $d)->unique()->values()->all()
                : (($classroom->weekday !== null) ? [(int) $classroom->weekday] : []);

            $scheduledDates = $classroom->scheduledWeekdayDatesInMonth($weekdayList, $monthStart, $monthEnd);
            $scheduledDates = Classroom::mergeRecurringDatesWithExtras(
                $scheduledDates,
                $classroom->extra_sessions,
                $monthStart,
                $monthEnd,
                $classroom,
                $student->id,
            );
            $expectedDays = count($scheduledDates);

            $records = collect($attendanceByClassroom->get($classroom->id, collect()));
            $recordsByDate = $records->groupBy(fn ($r) => Carbon::parse($r->class_date)->toDateString());
            // 補課依「補課班級」歸帳，可能來自其他班級的點名紀錄。
            $makeupRecords = collect($makeupByClassroom->get($classroom->id, collect()));
            $makeupMap = MakeupAttendanceNote::originalMissedToMakeupSessionMap(
                $makeupRecords->all(),
            );
            $dateBoxes = collect($scheduledDates)->map(function (string $date) use ($recordsByDate, $makeupMap): array {
                $dateRecords = collect($recordsByDate->get($date, collect()));
                $presentOnDay = $dateRecords->contains(fn ($r) => in_array($r->status, ['present', 'late'], true));
                $excusedOnDay = $dateRecords->contains(fn ($r) => $r->status === 'excused');
                $makeupSessionDate = $makeupMap[$date] ?? null;
                $madeUp = $makeupSessionDate !== null;
                $attended = $presentOnDay || $madeUp;
                $isExcused = $excusedOnDay && ! $presentOnDay && ! $madeUp;

                $displayText = '未出席';
                $makeupNote = null;
                if ($presentOnDay) {
                    $displayText = '已出席';
                } elseif ($madeUp) {
                    // 已補課：視為已出席，並標註實際補課時間。
                    $displayText = '已出席';
                    $makeupNote = '已於 '.$this->formatMakeupClassDisplay($makeupSessionDate).' 補課';
                } elseif ($isExcused) {
                    $displayText = '請假';
                }

                return [
                    'date' => $date,
                    'attended' => $attended,
                    'use_present_style' => $presentOnDay || $madeUp,
                    'is_excused' => $isExcused,
                    'display_text' => $displayText,
                    'makeup_note' => $makeupNote,
                ];
            })->values()->all();
            $attendedCount = collect($dateBoxes)->where('attended', true)->count();
            $absentCount = max($expectedDays - $attendedCount, 0);
            $makeupDays = collect(array_keys($makeupMap))->filter(fn ($orig) => in_array($orig, $scheduledDates, true))->count();

            // 加課：歸到本班的加課出勤（額外多上的課）。
            $extras = collect($extraByClassroom->get($classroom->id, collect()));
            $extraDays = $extras->count();
            $extraBoxes = $extras
                ->sortBy(fn ($r) => Carbon::parse($r->class_date)->toDateString())
                ->map(fn ($r) => [
                    'date' => Carbon::parse($r->class_date)->toDateString(),
                    'display_text' => '已加課',
                ])
                ->values()
                ->all();

            // 實際出席天數 = 應上課天數 + 加課天數；出席率 = 已出席（含加課）／實際出席天數。
            $attendedInclExtra = $attendedCount + $extraDays;
            $actualTotal = $expectedDays + $extraDays;
            $attendanceRate = $actualTotal > 0 ? round(($attendedInclExtra / $actualTotal) * 100, 1) : null;

            $makeupBoxesGrouped = [];
            foreach ($makeupMap as $originalDate => $sessionDate) {
                if (! in_array($originalDate, $scheduledDates, true)) {
                    continue;
                }
                if (! isset($makeupBoxesGrouped[$sessionDate])) {
                    $makeupBoxesGrouped[$sessionDate] = [
                        'makeup_session_date' => $sessionDate,
                        'makeup_time_display' => $this->formatMakeupClassDisplay($sessionDate),
                        'original_dates' => [],
                    ];
                }
                $makeupBoxesGrouped[$sessionDate]['original_dates'][] = $originalDate;
            }
            $makeupBoxes = collect($makeupBoxesGrouped)
                ->map(function (array $box): array {
                    $box['original_dates'] = array_values(array_unique($box['original_dates']));
                    sort($box['original_dates']);

                    return $box;
                })
                ->sortBy('makeup_session_date')
                ->values()
                ->all();

            return [
                'classroom_id' => $classroom->id,
                'classroom_name' => $classroom->name,
                'course_name' => $classroom->course?->name ?? '-',
                'course_category_name' => $classroom->course?->courseCategory?->name ?? '-',
                'weekday_labels' => implode('、', array_map(fn ($d) => '週'.$this->weekdayLabel($d), $weekdayList)),
                'expected_days' => $expectedDays,
                'attended_days' => $attendedInclExtra,
                'actual_total_days' => $actualTotal,
                'absent_days' => $absentCount,
                'makeup_days' => $makeupDays,
                'extra_days' => $extraDays,
                'attendance_rate' => $attendanceRate,
                'date_boxes' => $dateBoxes,
                'makeup_boxes' => $makeupBoxes,
                'extra_boxes' => $extraBoxes,
            ];
        })->values();

        return Inertia::render('Students/AttendanceRate', [
            'student' => [
                'id' => $student->id,
                'name' => $student->name,
            ],
            'filters' => [
                'year' => (string) $year,
                'month' => (string) $month,
            ],
            'rows' => $rows,
        ]);
    }

    public function coursesSchedule(Student $student): Response
    {
        $this->authorizeTeacherCanViewStudent($student);

        $student->loadMissing('gradeLevel:id,name');
        $gradeName = $student->gradeLevel?->name;

        // 進行中課程：有未取消的收款帳期即顯示（各科繳費期別可不相同）；
        // 已停修者不列入。勿要求「帳期含本月」，否則先繳完前期的科會從列表消失。
        $droppedCourseIds = [];
        if (Schema::hasTable('student_course_drops')) {
            $droppedCourseIds = StudentCourseDrop::query()
                ->where('student_id', $student->id)
                ->pluck('course_id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }

        $activeCourseIds = Reconciliation::query()
            ->where('student_id', $student->id)
            ->where('status', '!=', 'cancelled')
            ->whereNotNull('course_id')
            ->when($droppedCourseIds !== [], fn ($q) => $q->whereNotIn('course_id', $droppedCourseIds))
            ->distinct()
            ->pluck('course_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        $courses = $activeCourseIds === []
            ? collect()
            : Course::query()
                ->whereIn('id', $activeCourseIds)
                ->with('courseCategory:id,name')
                ->orderBy('name')
                ->get()
                ->keyBy('id');

        $courseRows = collect($activeCourseIds)
            ->map(function (int $courseId) use ($courses, $gradeName): ?array {
                /** @var Course|null $course */
                $course = $courses->get($courseId);
                if ($course === null) {
                    return null;
                }

                return [
                    'course_id' => $course->id,
                    'course_category_name' => $course->courseCategory?->name ?? '—',
                    'course_name' => $course->name,
                    'schedule_label' => $this->courseScheduleLabel($course, $gradeName),
                    'can_delete' => true,
                ];
            })
            ->filter()
            ->sortBy(fn (array $row) => [$row['course_category_name'], $row['course_name']])
            ->values()
            ->all();

        $scheduleClassrooms = $courses
            ->map(fn (Course $course) => $this->courseAsScheduleClassroom($course, $gradeName))
            ->values()
            ->all();

        return Inertia::render('Students/CoursesSchedule', [
            'student' => [
                'id' => $student->id,
                'name' => $student->name,
                'student_code' => $student->student_code,
            ],
            'courseRows' => $courseRows,
            'scheduleClassrooms' => $scheduleClassrooms,
            'canManageCourses' => true,
        ]);
    }

    public function destroyCourse(Student $student, Course $course): RedirectResponse
    {
        $this->authorizeTeacherCanViewStudent($student);

        // 只取消未繳；已繳紀錄永久保留於繳費明細（即使之後停修）
        $cancelled = Reconciliation::query()
            ->where('student_id', $student->id)
            ->where('course_id', $course->id)
            ->where('status', 'unpaid')
            ->update(['status' => 'cancelled']);

        if (Schema::hasTable('student_course_drops')) {
            StudentCourseDrop::query()->updateOrCreate(
                [
                    'student_id' => $student->id,
                    'course_id' => $course->id,
                ],
                [
                    'dropped_at' => now(),
                ]
            );
        }

        $message = $cancelled > 0
            ? "已停修「{$course->name}」，並取消 {$cancelled} 筆未繳帳期；已繳紀錄仍保留於繳費明細。"
            : "已停修「{$course->name}」；已繳紀錄仍保留於繳費明細。";

        return back()->with('success', $message);
    }

    /**
     * @return array<string, mixed>
     */
    private function courseAsScheduleClassroom(Course $course, ?string $gradeName = null): array
    {
        $category = $course->courseCategory
            ? ['name' => $course->courseCategory->name]
            : null;

        $normalized = WeekdayDates::normalizeSchedules(
            is_array($course->schedules) ? $course->schedules : []
        );
        $filtered = WeekdayDates::schedulesForLevel($normalized, $gradeName);

        $schedules = collect($filtered)
            ->filter(function (array $row) {
                return isset($row['weekday'], $row['start_time'], $row['end_time'])
                    && $row['start_time'] !== null
                    && $row['end_time'] !== null
                    && $row['start_time'] !== ''
                    && $row['end_time'] !== '';
            })
            ->map(function (array $row) use ($course, $category) {
                $level = isset($row['level']) ? trim((string) $row['level']) : '';

                return [
                    'weekday' => (int) $row['weekday'],
                    'start_time' => $this->normalizeScheduleTime((string) $row['start_time']),
                    'end_time' => $this->normalizeScheduleTime((string) $row['end_time']),
                    'level' => $level !== '' ? $level : null,
                    'course' => [
                        'name' => $level !== '' ? $level : $course->name,
                        'course_category' => $category,
                    ],
                ];
            })
            ->values()
            ->all();

        return array_merge([
            'id' => $course->id,
            'name' => $course->name,
            'color' => $course->color,
            'schedules' => $schedules,
            'extra_sessions' => [],
            'course' => [
                'name' => $course->name,
                'course_category' => $category,
            ],
            'teacher' => null,
        ], $course->scheduleDatePayload());
    }

    private function courseScheduleLabel(Course $course, ?string $gradeName = null): string
    {
        $normalized = WeekdayDates::normalizeSchedules(
            is_array($course->schedules) ? $course->schedules : []
        );
        $filtered = WeekdayDates::schedulesForLevel($normalized, $gradeName);

        $rows = collect($filtered)
            ->filter(fn (array $row) => isset($row['weekday']))
            ->map(function (array $row): string {
                $day = $this->weekdayLabel((int) $row['weekday']);
                $start = isset($row['start_time']) && $row['start_time'] !== null
                    ? substr((string) $row['start_time'], 0, 5)
                    : '';
                $end = isset($row['end_time']) && $row['end_time'] !== null
                    ? substr((string) $row['end_time'], 0, 5)
                    : '';

                return ($start !== '' && $end !== '') ? "週{$day} {$start}-{$end}" : "週{$day}";
            })
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($rows !== []) {
            return implode('｜', $rows);
        }

        $weekdays = is_array($course->weekdays) ? $course->weekdays : [];
        if ($weekdays === []) {
            return '—';
        }

        $labels = collect($weekdays)
            ->map(fn ($d) => $this->weekdayLabel((int) $d))
            ->filter()
            ->values()
            ->all();

        return $labels === [] ? '—' : '週'.implode('、', $labels);
    }

    private function normalizeScheduleTime(string $time): string
    {
        $time = trim($time);
        if (preg_match('/^\d{1,2}:\d{2}$/', $time)) {
            return $time.':00';
        }

        return $time;
    }

    /**
     * @return array<int, array{id: int, name: string, color: string|null, course_label: string}>
     */
    private function classroomOptionsForForm(?User $user): array
    {
        $query = Classroom::query()
            ->where('status', 'active')
            ->with(['course.courseCategory', 'course.coursePrices'])
            ->orderBy('name');

        if ($user?->role === User::ROLE_TEACHER) {
            $teacherId = $user->teacher?->id;
            if ($teacherId === null) {
                return [];
            }
            $query->where('teacher_id', $teacherId);
        }

        return $query->get()->map(function (Classroom $classroom): array {
            $course = $classroom->course;

            return [
                'id' => $classroom->id,
                'name' => $classroom->name,
                'color' => $classroom->color,
                'course_label' => $course !== null
                    ? $this->formatCourseLabelForOption($course)
                    : '—',
                'course_prices' => $course !== null
                    ? $course->coursePrices->map(fn ($p) => [
                        'level' => $p->level,
                        'duration_hours' => (float) ($p->duration_hours ?? 1.0),
                        'tuition' => (int) $p->tuition,
                    ])->values()->all()
                    : [],
            ];
        })->values()->all();
    }

    private function formatCourseLabelForOption(Course $course): string
    {
        $category = $course->courseCategory?->name ?? '—';
        $prices = $course->coursePrices;
        if ($prices->isEmpty()) {
            return "{$category} / {$course->name}";
        }

        $tiers = CourseTuition::formatPriceTiersSummary($prices);

        return "{$category} / {$course->name}（{$tiers}）";
    }

    /**
     * 將該學生所有「上課中」報名的學費，依新年級重新對應課程年級價。
     * 已繳費的月份以 Reconciliation 快照顯示，因此不受此變更影響。
     */
    private function repriceActiveEnrollmentsForGrade(Student $student): void
    {
        $student->loadMissing('gradeLevel');
        $gradeName = $student->gradeLevel?->name;

        $enrollments = Enrollment::query()
            ->where('student_id', $student->id)
            ->where('status', 'active')
            ->with('classroom.course.coursePrices')
            ->get();

        foreach ($enrollments as $enrollment) {
            $prices = $enrollment->classroom?->course?->coursePrices;
            if ($prices === null) {
                continue;
            }
            EnrollmentTuitionSync::seedFromCoursePrices(
                $enrollment,
                $prices,
                $gradeName,
            );
        }
    }

    private function authorizeTeacherCanViewStudent(Student $student): void
    {
        $user = auth()->user();
        if ($user?->role !== User::ROLE_TEACHER) {
            return;
        }
        $teacherId = $user->teacher?->id;
        if ($teacherId === null) {
            abort(403, '你沒有可查看的學生資料。');
        }

        $canView = $student->enrollments()
            ->whereHas('classroom', fn ($q) => $q->where('teacher_id', $teacherId))
            ->exists();
        if (! $canView) {
            abort(403, '你只能查看自己班級的學生資料。');
        }
    }

    private function weekdayLabel(int $weekday): string
    {
        return match ($weekday) {
            1 => '一',
            2 => '二',
            3 => '三',
            4 => '四',
            5 => '五',
            6 => '六',
            7 => '日',
            default => '?',
        };
    }

    private function formatMakeupClassDisplay(string $dateYmd): string
    {
        try {
            $d = Carbon::parse($dateYmd)->startOfDay();
            $w = match ($d->dayOfWeek) {
                0 => '日',
                1 => '一',
                2 => '二',
                3 => '三',
                4 => '四',
                5 => '五',
                6 => '六',
                default => '?',
            };

            return $d->format('Y-m-d').'（週'.$w.'）';
        } catch (\Throwable) {
            return $dateYmd;
        }
    }

    /**
     * @return list<array{id:int,year_code:string,name:string,is_current:bool}>
     */
    private function academicYearOptions(): array
    {
        return AcademicYear::query()
            ->orderByDesc('year_code')
            ->get(['id', 'year_code', 'name', 'is_current'])
            ->map(fn (AcademicYear $y): array => [
                'id' => $y->id,
                'year_code' => $y->year_code,
                'name' => $y->displayName(),
                'is_current' => $y->is_current,
            ])
            ->all();
    }

    /**
     * @return list<array{id:int,name:string,code:int,code_padded:string}>
     */
    private function gradeLevelOptions(): array
    {
        return GradeLevel::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('code')
            ->get(['id', 'name', 'code'])
            ->map(fn (GradeLevel $g): array => [
                'id' => $g->id,
                'name' => $g->name,
                'code' => $g->code,
                'code_padded' => $g->codePadded(),
            ])
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function studentContactRules(): array
    {
        return [
            'parent_phones' => ['nullable', 'array'],
            'parent_phones.*.title' => ['nullable', 'string', 'max:32'],
            'parent_phones.*.phone' => ['nullable', 'string', 'max:32'],
            'siblings' => ['nullable', 'array'],
            'siblings.*.relation' => ['nullable', 'string', 'max:16'],
            'siblings.*.name' => ['nullable', 'string', 'max:64'],
            'siblings.*.school' => ['nullable', 'string', 'max:255'],
            'siblings.*.grade' => ['nullable', 'string', 'max:32'],
            'address_city' => ['nullable', 'string', 'max:32'],
            'address_district' => ['nullable', 'string', 'max:32'],
            'address_zip' => ['nullable', 'string', 'max:8'],
            'address_detail' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function prepareStudentPayload(array $validated): array
    {
        $phones = collect($validated['parent_phones'] ?? [])
            ->map(fn ($phone): array => [
                'title' => trim((string) ($phone['title'] ?? '')),
                'phone' => trim((string) ($phone['phone'] ?? '')),
            ])
            ->filter(fn (array $phone): bool => $phone['title'] !== '' || $phone['phone'] !== '')
            ->values()
            ->all();

        $validated['parent_phones'] = $phones !== [] ? $phones : null;
        $first = $phones[0] ?? null;
        $validated['parent_name'] = $first['title'] ?? null;
        $validated['parent_phone'] = $first['phone'] ?? null;

        $siblings = collect($validated['siblings'] ?? [])
            ->map(fn ($sibling): array => [
                'relation' => trim((string) ($sibling['relation'] ?? '')),
                'name' => trim((string) ($sibling['name'] ?? '')),
                'school' => trim((string) ($sibling['school'] ?? '')),
                'grade' => trim((string) ($sibling['grade'] ?? '')),
            ])
            ->filter(fn (array $sibling): bool => $sibling['name'] !== ''
                || $sibling['school'] !== ''
                || $sibling['grade'] !== '')
            ->values()
            ->all();
        $validated['siblings'] = $siblings !== [] ? $siblings : null;

        $zip = trim((string) ($validated['address_zip'] ?? ''));
        $city = trim((string) ($validated['address_city'] ?? ''));
        $district = trim((string) ($validated['address_district'] ?? ''));
        $detail = trim((string) ($validated['address_detail'] ?? ''));

        $validated['address_city'] = $city !== '' ? $city : null;
        $validated['address_district'] = $district !== '' ? $district : null;
        $validated['address_zip'] = $zip !== '' ? $zip : null;
        $validated['address_detail'] = $detail !== '' ? $detail : null;

        $addressParts = array_filter([$zip, $city.$district, $detail], fn (string $part): bool => $part !== '');
        $validated['address'] = $addressParts !== [] ? implode(' ', $addressParts) : null;

        return $validated;
    }

    /**
     * @return list<array{title:string,phone:string}>
     */
    private function parentPhonesForForm(Student $student): array
    {
        if (is_array($student->parent_phones) && $student->parent_phones !== []) {
            return array_map(fn (array $phone): array => [
                'title' => (string) ($phone['title'] ?? ''),
                'phone' => (string) ($phone['phone'] ?? ''),
            ], $student->parent_phones);
        }

        if ($student->parent_phone || $student->parent_name) {
            return [
                ['title' => $student->parent_name ?? '', 'phone' => $student->parent_phone ?? ''],
                ['title' => '', 'phone' => ''],
            ];
        }

        return [
            ['title' => '', 'phone' => ''],
            ['title' => '', 'phone' => ''],
        ];
    }

    /**
     * @return list<array{relation:string,name:string,school:string,grade:string}>
     */
    private function siblingsForForm(Student $student): array
    {
        if (! is_array($student->siblings)) {
            return [];
        }

        return array_values(array_map(fn (array $sibling): array => [
            'relation' => (string) ($sibling['relation'] ?? ''),
            'name' => (string) ($sibling['name'] ?? ''),
            'school' => (string) ($sibling['school'] ?? ''),
            'grade' => (string) ($sibling['grade'] ?? ''),
        ], $student->siblings));
    }
}
