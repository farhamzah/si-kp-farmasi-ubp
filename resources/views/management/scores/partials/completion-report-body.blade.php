<header>
    <h1>REKAP KEKURANGAN PENYELESAIAN KP</h1>
    <p>SI-KP Farmasi UBP · {{ $filters['Periode'] }} · {{ now()->translatedFormat('d F Y H:i') }} WIB</p>
</header>
<p>Pencarian: {{ $filters['Pencarian'] }} · Jenis: {{ $filters['Kekurangan'] }} · Total: {{ $rows->count() }} mahasiswa</p>
@if($period && ! $period->score_visible_to_students)
    <p class="notice">Akses nilai periode masih ditutup oleh koordinator dan tidak dihitung sebagai kekurangan individu.</p>
@endif
<table>
    <thead><tr><th class="number">No</th><th>Mahasiswa</th><th class="nim">NIM</th><th>Tempat KP</th><th class="issues">Yang Belum Lengkap</th></tr></thead>
    <tbody>
        @forelse($rows as $row)
            <tr><td class="number">{{ $loop->iteration }}</td><td>{{ $row['student'] }}</td><td>{{ $row['nim'] }}</td><td>{{ $row['place'] }}</td><td>{{ implode('; ', $row['issues']) }}</td></tr>
        @empty
            <tr><td colspan="5">Tidak ada kekurangan sesuai filter.</td></tr>
        @endforelse
    </tbody>
</table>
