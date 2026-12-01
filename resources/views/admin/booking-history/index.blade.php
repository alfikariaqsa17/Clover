@extends('layouts.admin')
@section('title', 'Riwayat Jasa')

@section('content')
@php $qs = fn (array $o = []) => array_merge(request()->except(['page', 'ekspor', 'format']), $o); @endphp
<div class="ah">
    <h1>Riwayat jasa</h1>
    @if($tab === 'booking')
        <div class="row" style="gap:8px">
            <a class="btn btn-glass btn-sm" href="{{ route('admin.booking-history.index', $qs(['ekspor' => 1, 'format' => 'xlsx'])) }}">Unduh Excel</a>
            <a class="btn btn-ghost btn-sm" href="{{ route('admin.booking-history.index', $qs(['ekspor' => 1, 'format' => 'csv'])) }}">CSV</a>
        </div>
    @endif
</div>

<div class="htabs" role="tablist">
    <a role="tab" aria-selected="{{ $tab === 'booking' ? 'true' : 'false' }}" class="{{ $tab === 'booking' ? 'on' : '' }}" href="{{ route('admin.booking-history.index', request()->only(['q', 'dari', 'sampai'])) }}">Per pemesanan</a>
    <a role="tab" aria-selected="{{ $tab === 'log' ? 'true' : 'false' }}" class="{{ $tab === 'log' ? 'on' : '' }}" href="{{ route('admin.booking-history.index', ['tab' => 'log'] + request()->only(['q', 'dari', 'sampai'])) }}">Log aktivitas</a>
</div>

<form method="GET" class="filters">
    @if($tab === 'log')<input type="hidden" name="tab" value="log">@endif
    <input type="search" name="q" value="{{ request('q') }}" placeholder="Cari kode / nama / WhatsApp…" aria-label="Cari">
    @if($tab === 'booking')
        <select name="status" aria-label="Filter status" data-auto><option value="">Semua status</option>@foreach($statuses as $s)<option value="{{ $s }}" @selected($status === $s)>{{ $s }}</option>@endforeach</select>
        <select name="layanan" aria-label="Filter layanan" data-auto><option value="">Semua layanan</option>@foreach($services as $sv)<option value="{{ $sv->id }}" @selected((int) request('layanan') === $sv->id)>{{ $sv->name }}</option>@endforeach</select>
    @else
        <select name="aksi" aria-label="Filter kejadian" data-auto><option value="">Semua kejadian</option>@foreach($actions as $k => $label)<option value="{{ $k }}" @selected($action === $k)>{{ $label }}</option>@endforeach</select>
    @endif
    <label class="sr-only" for="dr">Dari tanggal</label><input id="dr" type="date" name="dari" value="{{ request('dari') }}" title="Dari tanggal {{ $tab === 'log' ? 'kejadian' : 'kunjungan' }}">
    <label class="sr-only" for="sp">Sampai tanggal</label><input id="sp" type="date" name="sampai" value="{{ request('sampai') }}" title="Sampai tanggal {{ $tab === 'log' ? 'kejadian' : 'kunjungan' }}">
    @if($tab === 'booking')<label class="row" style="gap:6px;font-size:.9rem"><input type="checkbox" name="diubah" value="1" @checked(request()->boolean('diubah'))> Pernah dijadwal ulang</label>@endif
    <button class="btn btn-glass btn-sm">Terapkan</button>
    @if(request()->except('tab'))<a class="btn btn-ghost btn-sm" href="{{ route('admin.booking-history.index', $tab === 'log' ? ['tab' => 'log'] : []) }}">Reset</a>@endif
</form>

@if($tab === 'booking')
<div class="cards">
    <div class="kpi"><small>Total pemesanan</small><b>{{ $stats['total'] }}</b></div>
    @foreach($stats['by'] as $label => $n)
        <a class="kpi" href="{{ route('admin.booking-history.index', $qs(['status' => $label])) }}"><small>{{ $label }}</small><b>{{ $n }}</b></a>
    @endforeach
    <a class="kpi" href="{{ route('admin.booking-history.index', $qs(['diubah' => 1])) }}"><small>Pernah dijadwal ulang</small><b>{{ $stats['rescheduled'] }}</b></a>
</div>

<div class="tbw"><table class="tb">
    <thead><tr><th>Kode</th><th>Pelanggan</th><th>Layanan &amp; jadwal</th><th>Status</th><th>Riwayat</th></tr></thead>
    <tbody>
    @forelse($bookings as $b)
        @php $tl = $b->timeline(); @endphp
        <tr>
            <td><b>{{ $b->code }}</b><br><small class="muted">Dibuat {{ $b->created_at->format('d-m-Y H:i') }}</small></td>
            <td>{{ $b->name }}<br><small><a href="https://wa.me/{{ preg_replace('/\D/', '', $b->whatsapp) }}" target="_blank" rel="noopener"><u>{{ $b->whatsapp }}</u></a></small></td>
            <td>{{ $b->service_name }}<br><small class="muted">{{ $b->date->format('d-m-Y') }} · {{ $b->time }} · {{ $b->area }} m²</small>
                @if($b->reschedule_count)<br><small class="muted">Dijadwal ulang {{ $b->reschedule_count }}x</small>@endif
                @if($b->status === 'Dibatalkan' && $b->cancel_reason)<br><small class="muted">Alasan: {{ $b->cancel_reason }}</small>@endif</td>
            <td><span class="status s-{{ \Illuminate\Support\Str::slug($b->status) }}">{{ $b->status }}</span></td>
            <td style="min-width:240px">
                <details class="hist">
                    <summary>{{ count($tl) }} kejadian · terakhir {{ end($tl)['at']->diffForHumans() }}</summary>
                    <ol class="tl">
                        @foreach($tl as $e)
                            <li><b>{{ $e['title'] }}</b> <small class="muted">{{ $e['at']->format('d-m-Y H:i') }}</small>
                                @if($e['detail'])<br><small>{{ $e['detail'] }}</small>@endif
                                <br><small class="muted">oleh {{ $e['who'] }}</small></li>
                        @endforeach
                    </ol>
                </details>
                <a class="btn btn-ghost btn-sm" style="margin-top:6px" href="{{ route('admin.bookings.index', ['tanggal' => $b->date->toDateString()]) }}">Kelola booking</a>
            </td>
        </tr>
    @empty
        <tr><td colspan="5">Tidak ada pemesanan yang cocok dengan filter.</td></tr>
    @endforelse
    </tbody>
</table></div>
{{ $bookings->links() }}
@else
<div class="tbw"><table class="tb">
    <thead><tr><th>Waktu</th><th>Kejadian</th><th>Pemesanan</th><th>Oleh</th><th>Keterangan</th></tr></thead>
    <tbody>
    @forelse($logs as $l)
        <tr>
            <td>{{ $l->created_at->format('d-m-Y') }}<br><small class="muted">{{ $l->created_at->format('H:i') }}</small></td>
            <td><b>{{ $l->action_label }}</b>@if($l->from_status || $l->to_status)<br><small class="muted">{{ $l->from_status ?: '—' }} → {{ $l->to_status ?: '—' }}</small>@endif</td>
            <td>{{ $l->booking_code }}<br><small class="muted">{{ $l->customer_name }} · {{ $l->service_name }}</small></td>
            <td>{{ $l->actor_label }}</td>
            <td>{{ $l->detail ?: '—' }}</td>
        </tr>
    @empty
        <tr><td colspan="5">Belum ada aktivitas tercatat. Riwayat mulai terisi sejak fitur ini dipasang.</td></tr>
    @endforelse
    </tbody>
</table></div>
{{ $logs->links() }}
@endif
@endsection
