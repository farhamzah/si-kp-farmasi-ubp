<header>
    <div class="brand-row">
        @if($logoSrc)<img src="{{ $logoSrc }}" alt="Logo UBP" class="logo">@endif
        <div>
            <div class="foundation">YAYASAN PEMBINA PERGURUAN TINGGI PANGKAL PERJUANGAN</div>
            <div class="university">UNIVERSITAS BUANA PERJUANGAN KARAWANG</div>
            <div class="faculty">FAKULTAS FARMASI</div>
            <div class="address">Jl. HS. Ronggo Waluyo, Puseurjaya, Telukjambe Timur, Karawang 41361</div>
        </div>
    </div>
    <div class="divider"></div>
    <h1>MONITORING NILAI KP</h1>
    <p class="generated">Dicetak dari SI-KP Farmasi UBP pada {{ now()->translatedFormat('d F Y H:i') }} WIB</p>
</header>

<div class="meta">
    <span>Periode: <strong>{{ $filters['Periode'] }}</strong></span>
    <span>Pencarian: <strong>{{ $filters['Pencarian'] }}</strong></span>
    <span>Jumlah: <strong>{{ $rows->count() }} mahasiswa</strong></span>
</div>

<table>
    <thead><tr><th class="number">No</th><th>Mahasiswa</th><th class="nim">NIM</th><th>Tempat KP</th><th class="completion">Kelengkapan</th><th class="score">Nilai Akhir</th><th class="status">Status Nilai</th></tr></thead>
    <tbody>
        @forelse($rows as $row)
            <tr>
                <td class="number">{{ $row['number'] }}</td>
                <td>{{ $row['student'] }}</td>
                <td>{{ $row['nim'] }}</td>
                <td>{{ $row['place'] }}</td>
                <td>{{ $row['completion'] }}% - {{ $row['completion_label'] }}</td>
                <td class="score">{{ $row['final_score'] ?? '-' }}</td>
                <td>{{ $row['status'] }}</td>
            </tr>
        @empty
            <tr><td colspan="7" class="empty">Belum ada mahasiswa sesuai filter.</td></tr>
        @endforelse
    </tbody>
</table>
<p class="footnote">Dokumen internal koordinator. Nilai yang belum dihitung atau belum final tidak menyatakan hasil akhir mahasiswa.</p>
