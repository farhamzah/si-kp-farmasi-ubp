<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Monitoring Nilai KP</title>
    <style>
        @page { size: A4 landscape; margin: 10mm; }
        * { box-sizing: border-box; }
        body { background: #eaf7f8; color: #0f172a; font-family: Arial, sans-serif; margin: 0; padding: 20px; }
        .toolbar { display: flex; gap: 8px; justify-content: flex-end; margin: 0 auto 12px; max-width: 1120px; }
        .toolbar a, .toolbar button { background: #fff; border: 1px solid #cbd5e1; border-radius: 6px; color: #0f172a; cursor: pointer; font-size: 13px; font-weight: 700; padding: 9px 12px; text-decoration: none; }
        .toolbar .primary { background: #0e7490; border-color: #0e7490; color: #fff; }
        .sheet { background: #fff; box-shadow: 0 8px 24px rgba(15, 23, 42, .12); margin: 0 auto; max-width: 1120px; min-height: 730px; padding: 28px 34px; }
        .brand-row { align-items: center; display: flex; gap: 16px; justify-content: center; text-align: center; }
        .logo { height: 66px; object-fit: contain; width: 80px; }
        .foundation { font-size: 10px; font-weight: 700; } .university { font-size: 18px; font-weight: 800; } .faculty { font-size: 16px; font-weight: 800; } .address { font-size: 9px; margin-top: 4px; }
        .divider { border-top: 2px solid #0f172a; margin: 10px 0 14px; } h1 { font-size: 18px; margin: 0; text-align: center; text-decoration: underline; } .generated { color: #64748b; font-size: 10px; text-align: center; }
        .meta { display: flex; flex-wrap: wrap; gap: 8px 20px; font-size: 11px; margin: 16px 0 12px; }
        table { border-collapse: collapse; table-layout: fixed; width: 100%; } th, td { border: 1px solid #cbd5e1; overflow-wrap: anywhere; padding: 7px; text-align: left; vertical-align: top; } th { background: #ecfeff; color: #155e75; font-size: 9px; text-transform: uppercase; } td { font-size: 10px; line-height: 1.35; }
        .number { text-align: center; width: 5%; } .nim { width: 15%; } .completion { width: 15%; } .score { text-align: right; width: 10%; } .status { width: 13%; } .empty { color: #64748b; padding: 24px; text-align: center; } .footnote { color: #64748b; font-size: 10px; margin-top: 10px; }
        @media print { body { background: #fff; padding: 0; } .toolbar { display: none; } .sheet { box-shadow: none; max-width: none; min-height: 0; padding: 0; } tr { page-break-inside: avoid; } }
    </style>
</head>
<body @if($printMode) onload="window.print()" @endif>
    <div class="toolbar">
        <a href="{{ route('management.scores.index', ['section' => 'students'] + $query) }}">Kembali</a>
        <a href="{{ route('management.scores.students.download', ['format' => 'pdf'] + $query) }}">PDF</a>
        <a href="{{ route('management.scores.students.download', ['format' => 'excel'] + $query) }}">Excel</a>
        <button type="button" class="primary" onclick="window.print()">Print</button>
    </div>
    <main class="sheet">@include('management.scores.partials.student-report-body')</main>
</body>
</html>
