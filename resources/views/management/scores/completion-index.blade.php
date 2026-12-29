@extends('layouts.app')
@section('title', 'Rekap Kekurangan KP - '.config('app.name'))
@section('page_title', 'Rekap Kekurangan KP')
@section('content')
<div class="space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <a href="{{ route('management.scores.index', ['period' => $period?->id]) }}" class="text-sm font-semibold text-cyan-700">Kembali ke Monitoring Nilai</a>
        <div class="flex flex-wrap gap-2">
            <a target="_blank" href="{{ route('management.scores.completion.preview', $query) }}" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-semibold">Preview</a>
            <a target="_blank" href="{{ route('management.scores.completion.preview', ['print' => 1] + $query) }}" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-semibold">Print</a>
            <a href="{{ route('management.scores.completion.download', ['format' => 'pdf'] + $query) }}" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-semibold">PDF</a>
            <a href="{{ route('management.scores.completion.download', ['format' => 'excel'] + $query) }}" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-semibold">Excel</a>
        </div>
    </div>

    <form method="GET" class="grid gap-3 border-b border-slate-200 bg-white p-4 md:grid-cols-[1fr_220px_250px_auto]">
        <input name="q" value="{{ $query['q'] ?? '' }}" placeholder="Cari nama atau NIM" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
        <select name="period" aria-label="Periode KP" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
            @foreach($periods as $item)
                <option value="{{ $item->id }}" @selected($period?->id === $item->id)>{{ $item->name }}</option>
            @endforeach
        </select>
        <select name="missing" aria-label="Jenis kekurangan" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">
            <option value="">Semua kekurangan</option>
            @foreach($options as $key => $label)
                <option value="{{ $key }}" @selected(($query['missing'] ?? null) === $key)>{{ $label }}</option>
            @endforeach
        </select>
        <button class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white">Terapkan</button>
    </form>

    <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
        <strong>{{ $rows->count() }} mahasiswa belum lengkap</strong>
        @if($period && ! $period->score_visible_to_students)
            <span class="text-amber-800">Akses nilai periode masih ditutup. Ini pengaturan koordinator, bukan kekurangan individu.</span>
        @endif
    </div>
    <div class="overflow-x-auto border-t border-slate-200 bg-white">
        <table class="min-w-full divide-y divide-slate-100 text-sm">
            <thead class="bg-slate-50 text-left text-xs font-semibold uppercase text-slate-600"><tr><th class="px-4 py-3">Mahasiswa</th><th class="px-4 py-3">Tempat KP</th><th class="px-4 py-3">Belum Lengkap</th><th class="px-4 py-3">Aksi</th></tr></thead>
            <tbody class="divide-y divide-slate-100">
                @forelse($rows as $row)
                    <tr>
                        <td class="px-4 py-3"><strong>{{ $row['student'] }}</strong><div class="text-xs text-slate-500">{{ $row['nim'] }}</div></td>
                        <td class="px-4 py-3">{{ $row['place'] }}</td>
                        <td class="px-4 py-3"><ul class="space-y-1">@foreach($row['issues'] as $issue)<li>{{ $issue }}</li>@endforeach</ul></td>
                        <td class="px-4 py-3"><a class="font-semibold text-cyan-700" href="{{ route('management.scores.show', $row['assignment_id']) }}">Detail</a></td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="px-4 py-8 text-center text-slate-500">Tidak ada kekurangan sesuai filter.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
