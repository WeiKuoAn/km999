<?php

namespace Database\Seeders;

use App\Models\AcademicYear;
use App\Models\GradeLevel;
use App\Models\Reconciliation;
use App\Models\Student;
use App\Models\User;
use App\Support\BillingRenewal;
use App\Support\EnrollmentPricing;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * 國三「5 月學費折半」操作示範資料。
 *
 * 學生代號前綴 DEMO-MAY-；已繳 2027/1–3，下一期為 2027/4–5（含 5 月半價）。
 * 繳費名單請篩：年級＝國三、帳期起始＝2027-04。
 */
class MayHalfRosterDemoSeeder extends Seeder
{
    private const CODE_PREFIX = 'DEMO-MAY-';

    public function run(): void
    {
        $year = AcademicYear::query()->where('is_current', true)->first()
            ?? AcademicYear::query()->orderByDesc('year_code')->first();
        $grade9 = GradeLevel::query()
            ->where(function ($q): void {
                $q->where('name', '國三')->orWhere('code', 9);
            })
            ->first();
        $adminId = User::query()->where('role', 'admin')->value('id')
            ?? User::query()->value('id');

        if ($year === null || $grade9 === null) {
            $this->command?->error('找不到學年或國三年級，略過。');

            return;
        }

        $this->purgeExisting();

        /** @var list<array{code:string, name:string, courses:list<int>, note:string, pay_cycle?:string}> $demos */
        $demos = [
            [
                'code' => self::CODE_PREFIX.'CORE',
                'name' => '示範五月-英數理',
                'courses' => [1, 2, 3],
                'note' => '三科季繳；4–5 月名單，5 月應半價',
            ],
            [
                'code' => self::CODE_PREFIX.'CHS',
                'name' => '示範五月-國社',
                'courses' => [5, 7],
                'note' => '國社雙科；5 月半價',
            ],
            [
                'code' => self::CODE_PREFIX.'SCI',
                'name' => '示範五月-科研',
                'courses' => [4],
                'note' => '科研單科；5 月半價',
            ],
            [
                'code' => self::CODE_PREFIX.'ENG',
                'name' => '示範五月-英文單科',
                'courses' => [1],
                'note' => '英文單科月價；5 月半價',
            ],
            [
                'code' => self::CODE_PREFIX.'ALL',
                'name' => '示範五月-全科',
                'courses' => [1, 2, 3, 4, 5, 7],
                'note' => '英數理＋科研＋國社；5 月半價',
            ],
            [
                'code' => self::CODE_PREFIX.'MO',
                'name' => '示範五月-月繳英數',
                'courses' => [1, 2],
                'note' => '月繳標記；自訂期別仍推 4–5 剩餘月',
                'pay_cycle' => 'monthly',
            ],
        ];

        /** @var list<Student> $created */
        $created = [];

        DB::transaction(function () use ($demos, $year, $grade9, $adminId, &$created): void {
            foreach ($demos as $demo) {
                $payCycle = $demo['pay_cycle'] ?? 'quarterly';
                $student = Student::query()->create([
                    'student_code' => $demo['code'],
                    'name' => $demo['name'],
                    'academic_year_id' => $year->id,
                    'grade_level_id' => $grade9->id,
                    'intended_course_ids' => $demo['courses'],
                    'status' => 'active',
                    'note' => $demo['note'],
                    'phone' => '0900000000',
                    'parent_name' => '示範家長',
                    'parent_phone' => '0911111111',
                    'school_segment' => 'public',
                ]);

                $this->seedPaidJanToMar(
                    $student,
                    $demo['courses'],
                    $payCycle,
                    $adminId !== null ? (int) $adminId : null,
                );

                $created[] = $student->fresh(['gradeLevel', 'academicYear']);
            }
        });

        $this->command?->info('已建立 '.count($created).' 位示範生（代號 '.self::CODE_PREFIX.'*）。');
        $this->command?->info('繳費名單：年級＝國三 → 帳期起始選「2027/4 起」。');

        foreach ($created as $student) {
            $quote = $this->nextPeriodQuote($student);
            $may = collect($quote['lines'] ?? [])
                ->sum(fn (array $line): int => (int) ($line['tuition_months']['2027-5']['amount'] ?? 0));
            $apr = collect($quote['lines'] ?? [])
                ->sum(fn (array $line): int => (int) ($line['tuition_months']['2027-4']['amount'] ?? 0));
            $this->command?->line(sprintf(
                '  %s（%s）下一期學費約 %s（4月 %s＋5月 %s）',
                $student->name,
                $student->student_code,
                number_format((int) ($quote['tuition_total'] ?? 0)),
                number_format($apr),
                number_format($may),
            ));
        }
    }

    private function purgeExisting(): void
    {
        $ids = Student::query()
            ->where('student_code', 'like', self::CODE_PREFIX.'%')
            ->pluck('id');
        if ($ids->isEmpty()) {
            return;
        }

        Reconciliation::query()->whereIn('student_id', $ids)->delete();
        Student::query()->whereIn('id', $ids)->delete();
        $this->command?->warn('已清除舊的 '.self::CODE_PREFIX.'* 示範資料。');
    }

    /**
     * @param  list<int>  $courseIds
     */
    private function seedPaidJanToMar(
        Student $student,
        array $courseIds,
        string $payCycle,
        ?int $adminId,
    ): void {
        $student->load(['academicYear', 'gradeLevel']);
        $months = [
            [2027, 1],
            [2027, 2],
            [2027, 3],
        ];
        $monthKeys = array_map(
            fn (array $ym): string => $ym[0].'-'.$ym[1],
            $months,
        );
        $sessions = [];
        foreach ($months as [$y, $m]) {
            foreach ($courseIds as $courseId) {
                $sessions[] = [
                    'date' => sprintf('%04d-%02d-01', $y, $m),
                    'course_id' => (int) $courseId,
                ];
            }
        }

        $courseMonths = [];
        foreach ($courseIds as $courseId) {
            $courseMonths[(int) $courseId] = $monthKeys;
        }

        // 前置已繳期用原價試算（1–3 月無折半）；繳別寫入月繳／季繳供名單推期
        $quoteCycle = $payCycle === 'monthly' ? 'monthly' : 'quarterly';
        $quote = EnrollmentPricing::quote(
            $student,
            $courseIds,
            $quoteCycle,
            $sessions,
            courseMonths: $courseMonths,
        );

        BillingRenewal::persistQuote(
            $student,
            $payCycle === 'annual' ? 'quarterly' : $payCycle,
            $quote,
            paidDate: '2027-01-05',
            settledByUserId: $adminId,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function nextPeriodQuote(Student $student): array
    {
        $student->load(['academicYear', 'gradeLevel']);
        $ids = is_array($student->intended_course_ids)
            ? array_map('intval', $student->intended_course_ids)
            : [];
        $sessions = [];
        foreach ([4, 5] as $m) {
            foreach ($ids as $courseId) {
                $sessions[] = [
                    'date' => sprintf('2027-%02d-01', $m),
                    'course_id' => $courseId,
                ];
            }
        }
        $courseMonths = [];
        foreach ($ids as $courseId) {
            $courseMonths[$courseId] = ['2027-4', '2027-5'];
        }

        return EnrollmentPricing::quote(
            $student,
            $ids,
            'quarterly',
            $sessions,
            courseMonths: $courseMonths,
        );
    }
}
