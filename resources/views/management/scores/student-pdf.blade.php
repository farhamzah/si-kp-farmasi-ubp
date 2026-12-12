<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <style>
        @page { size: A4 landscape; margin: 10mm; }
        * { box-sizing: border-box; }
        body { color: #0f172a; font-family: DejaVu Sans, sans-serif; margin: 0; }
        .brand-row { text-align: center; } .logo { float: left; height: 60px; object-fit: contain; width: 78px; }
        .foundation { font-size: 8px; font-weight: 700; } .university { font-size: 15px; font-weight: 800; } .faculty { font-size: 13px; font-weight: 800; } .address { font-size: 7px; margin-top: 3px; }
        .divider { border-top: 2px solid #0f172a; clear: both; margin: 8px 0 11px; } h1 { font-size: 14px; margin: 0; text-align: center; text-decoration: underline; } .generated { color: #64748b; font-size: 7px; text-align: center; }
        .meta { font-size: 7px; margin: 11px 0 9px; } .meta span { display: inline-block; margin-right: 18px; }
        table { border-collapse: collapse; table-layout: fixed; width: 100%; } th, td { border: 1px solid #cbd5e1; overflow-wrap: anywhere; padding: 5px; text-align: left; vertical-align: top; } th { background: #ecfeff; color: #155e75; font-size: 7px; text-transform: uppercase; } td { font-size: 7px; line-height: 1.3; } tr { page-break-inside: avoid; }
        .number { text-align: center; width: 5%; } .nim { width: 15%; } .completion { width: 15%; } .score { text-align: right; width: 10%; } .status { width: 13%; } .empty { color: #64748b; padding: 20px; text-align: center; } .footnote { color: #64748b; font-size: 7px; margin-top: 8px; }
    </style>
</head>
<body>@include('management.scores.partials.student-report-body')</body>
</html>
