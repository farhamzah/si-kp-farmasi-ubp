<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Rekap Kekurangan KP</title>
    <style>
        @page { size: A4 landscape; margin: 10mm; }
        body { background: #edf8f8; color: #0f172a; font-family: Arial, sans-serif; margin: 20px; }
        .toolbar { display: flex; gap: 8px; justify-content: flex-end; margin: 0 auto 12px; max-width: 1120px; }
        .toolbar a, .toolbar button { background: white; border: 1px solid #cbd5e1; border-radius: 5px; color: #0f172a; cursor: pointer; font-size: 13px; font-weight: 700; padding: 8px 12px; text-decoration: none; }
        .sheet { background: white; margin: 0 auto; max-width: 1120px; min-height: 700px; padding: 26px; }
        h1 { border-bottom: 2px solid #0f172a; font-size: 18px; padding-bottom: 8px; text-align: center; }
        p { font-size: 11px; } .notice { color: #92400e; }
        table { border-collapse: collapse; table-layout: fixed; width: 100%; } th, td { border: 1px solid #cbd5e1; font-size: 10px; overflow-wrap: anywhere; padding: 7px; text-align: left; vertical-align: top; } th { background: #ecfeff; } .number { width: 5%; } .nim { width: 16%; } .issues { width: 42%; }
        @media print { body { background: white; margin: 0; } .toolbar { display: none; } .sheet { max-width: none; min-height: 0; padding: 0; } tr { page-break-inside: avoid; } }
    </style>
</head>
<body @if($printMode) onload="window.print()" @endif>
    <div class="toolbar">
        <a href="{{ route('management.scores.completion.index', $query) }}">Kembali</a>
        <a href="{{ route('management.scores.completion.download', ['format' => 'pdf'] + $query) }}">PDF</a>
        <a href="{{ route('management.scores.completion.download', ['format' => 'excel'] + $query) }}">Excel</a>
        <button onclick="window.print()">Print</button>
    </div>
    <main class="sheet">@include('management.scores.partials.completion-report-body')</main>
</body>
</html>
