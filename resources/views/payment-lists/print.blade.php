<!DOCTYPE html>
<html lang="zh-Hant">
<head>
    <meta charset="utf-8">
    <title>繳費名單</title>
    <style>
        * { box-sizing: border-box; }
        body {
            margin: 0;
            padding: 10mm 8mm;
            font-family: "Noto Sans TC", "Microsoft JhengHei", "PingFang TC", sans-serif;
            font-size: 14px;
            color: #111;
            line-height: 1.4;
        }
        .toolbar {
            display: flex;
            gap: 8px;
            align-items: center;
            margin-bottom: 12px;
        }
        .toolbar button, .toolbar a {
            appearance: none;
            border: 1px solid #166534;
            background: #166534;
            color: #fff;
            padding: 8px 14px;
            border-radius: 6px;
            text-decoration: none;
            font-size: 14px;
            cursor: pointer;
        }
        .toolbar a.secondary {
            background: #fff;
            color: #166534;
        }
        .meta {
            margin-bottom: 10px;
            color: #444;
            font-size: 13px;
            text-align: center;
        }
        .sheet {
            width: 100%;
            max-width: 190mm;
            margin: 0 auto 16mm;
            padding-bottom: 8mm;
            border-bottom: 2px dashed #94a3b8;
            page-break-after: always;
            break-after: page;
        }
        .sheet:last-of-type {
            margin-bottom: 0;
            padding-bottom: 0;
            border-bottom: none;
            page-break-after: auto;
            break-after: auto;
        }
        .grade-title {
            margin: 0 0 8px;
            text-align: center;
            font-size: 20px;
            font-weight: 700;
            letter-spacing: 0.08em;
        }
        .page-hint {
            display: block;
            margin: -4px 0 10px;
            text-align: center;
            color: #64748b;
            font-size: 12px;
        }
        .cols {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 8px;
            width: 100%;
        }
        table {
            width: 100%;
            border-collapse: collapse;
            table-layout: fixed;
        }
        /* 左右兩表列高固定，避免一邊因內容變高而錯位；列高預留科目兩行 */
        thead tr,
        tbody tr {
            height: 42px;
        }
        th, td {
            border: 1px solid #222;
            padding: 3px 2px;
            vertical-align: middle;
            text-align: center;
            height: 42px;
            overflow: hidden;
            white-space: nowrap;
            word-break: keep-all;
        }
        th {
            background: #f3f4f6;
            font-weight: 700;
            font-size: 12px;
        }
        td {
            font-size: 12px;
        }
        .name { width: 16%; }
        .subj {
            width: 34%;
            font-weight: 600;
            white-space: normal;
            line-height: 1.25;
            overflow-wrap: anywhere;
            word-break: break-word;
        }
        .fee {
            width: 16%;
            font-variant-numeric: tabular-nums;
            font-weight: 600;
            white-space: nowrap;
        }
        .receipt { width: 17%; }
        .note { width: 17%; }
        .empty td {
            height: 42px;
        }
        @media print {
            .toolbar { display: none !important; }
            .page-hint { display: none !important; }
            .sheet {
                margin-bottom: 0;
                padding-bottom: 0;
                border-bottom: none;
                max-width: none;
            }
            body { padding: 6mm; }
            @page { size: A4 portrait; margin: 8mm; }
        }
    </style>
</head>
<body>
    <div class="toolbar">
        <button type="button" onclick="window.print()">列印／另存 PDF</button>
        <a class="secondary" href="{{ route('payment-lists.index', array_filter(['q' => $q ?: null, 'year' => $yearLabel !== '全部' ? $yearLabel : null])) }}">返回繳費名單</a>
        <span style="color:#64748b;font-size:13px;">共 {{ count($gradeSheets) }} 張（每年級一張）</span>
    </div>

    @forelse ($gradeSheets as $sheet)
        @php
            $sheetRows = $sheet['rows'];
            $mid = (int) ceil(max(count($sheetRows), 1) / 2);
            $left = array_slice($sheetRows, 0, $mid);
            $right = array_slice($sheetRows, $mid);
            $rowCount = max(count($left), count($right), 1);
            $padTo = max($rowCount, 20);
            $sheetIndex = $loop->iteration;
            $sheetTotal = $loop->count;
            $periodLabels = collect($sheetRows)
                ->pluck('period_label')
                ->map(fn ($p) => trim((string) $p))
                ->filter()
                ->unique()
                ->values();
            $periodHeader = $periodLabels->isNotEmpty() ? $periodLabels->implode('、') : '—';
        @endphp

        <div class="sheet">
            <h2 class="grade-title">{{ $sheet['grade_name'] }}</h2>
            <span class="page-hint">第 {{ $sheetIndex }} / {{ $sheetTotal }} 張｜列印時各自成頁</span>
            <div class="meta">
                {{ $periodHeader }}｜年級 {{ $sheet['grade_name'] }}｜共 {{ count($sheetRows) }} 人｜產生時間 {{ $generatedAt }}
            </div>

            <div class="cols">
                @foreach ([$left, $right] as $columnRows)
                    <table>
                        <thead>
                            <tr>
                                <th class="name">姓名</th>
                                <th class="subj">科目</th>
                                <th class="fee">費用</th>
                                <th class="receipt">收據編號</th>
                                <th class="note">備註</th>
                            </tr>
                        </thead>
                        <tbody>
                            @if (count($sheetRows) === 0 && $loop->first)
                                <tr>
                                    <td colspan="5" style="color:#666;padding:16px;">本年級無待繳名單</td>
                                </tr>
                                @for ($i = 1; $i < $padTo; $i++)
                                    <tr class="empty">
                                        <td></td><td></td><td></td><td></td><td></td>
                                    </tr>
                                @endfor
                            @else
                                @foreach ($columnRows as $row)
                                    <tr>
                                        <td class="name">
                                            {{ $row['student_name'] }}
                                            @if (!empty($row['fee_overridden']))
                                                <span style="display:block;font-size:10px;color:#b45309;font-weight:700;">※手動調整</span>
                                            @endif
                                        </td>
                                        <td class="subj">{{ $row['subjects_label'] }}</td>
                                        <td class="fee">{{ number_format($row['fee']) }}</td>
                                        <td class="receipt"></td>
                                        <td class="note">{{ !empty($row['fee_overridden']) ? '手動調整' : '' }}{{ !empty($row['note']) ? (($row['fee_overridden'] ?? false) ? '；' : '').$row['note'] : '' }}</td>
                                    </tr>
                                @endforeach
                                @for ($i = count($columnRows); $i < $padTo; $i++)
                                    <tr class="empty">
                                        <td></td><td></td><td></td><td></td><td></td>
                                    </tr>
                                @endfor
                            @endif
                        </tbody>
                    </table>
                @endforeach
            </div>
        </div>
    @empty
        <div class="sheet">
            <div class="meta">
                —｜年級 —｜共 0 人｜產生時間 {{ $generatedAt }}
            </div>
            <table>
                <thead>
                    <tr>
                        <th class="name">姓名</th>
                        <th class="subj">科目</th>
                        <th class="fee">費用</th>
                        <th class="receipt">收據編號</th>
                        <th class="note">備註</th>
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        <td colspan="5" style="color:#666;padding:24px;">無待繳名單</td>
                    </tr>
                </tbody>
            </table>
        </div>
    @endforelse
</body>
</html>
