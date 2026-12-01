<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\BookingLog;
use App\Models\Service;
use App\Support\XlsxExport;
use Carbon\Carbon;
use Illuminate\Http\Request;

/** Riwayat jasa: pantauan seluruh pemesanan jasa + log aktivitas (siapa mengubah apa dan kapan). */
class BookingHistoryController extends Controller
{
    private function day(?string $v): ?string
    {
        try {
            return $v ? Carbon::parse($v)->toDateString() : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Pemesanan yang cocok dengan filter (tanpa filter status, agar ringkasan angka tetap utuh). */
    private function base(Request $r)
    {
        $q = trim((string) $r->query('q', ''));
        $from = $this->day($r->query('dari'));
        $to = $this->day($r->query('sampai'));

        return Booking::query()
            ->when($q !== '', fn ($x) => $x->where(fn ($w) => $w
                ->where('code', 'like', '%' . $q . '%')->orWhere('name', 'like', '%' . $q . '%')
                ->orWhere('whatsapp', 'like', '%' . $q . '%')->orWhere('service_name', 'like', '%' . $q . '%')))
            ->when((int) $r->query('layanan') > 0, fn ($x) => $x->where('service_id', (int) $r->query('layanan')))
            ->when($from, fn ($x) => $x->whereDate('date', '>=', $from))
            ->when($to, fn ($x) => $x->whereDate('date', '<=', $to))
            ->when($r->boolean('diubah'), fn ($x) => $x->where('reschedule_count', '>', 0));
    }

    public function index(Request $r)
    {
        $logReady = BookingLog::ensureTable();
        $tab = $r->query('tab') === 'log' ? 'log' : 'booking';
        $services = Service::orderBy('name')->get(['id', 'name']);

        if ($tab === 'log') {
            $from = $this->day($r->query('dari'));
            $to = $this->day($r->query('sampai'));
            $q = trim((string) $r->query('q', ''));
            $action = (string) $r->query('aksi', '');
            if (! $logReady) {   // tabel log tidak bisa dibuat (hak akses database): tampilkan kosong, bukan error
                $logs = new \Illuminate\Pagination\LengthAwarePaginator([], 0, 20, 1, ['path' => $r->url()]);

                return view('admin.booking-history.index', ['tab' => 'log', 'logs' => $logs, 'services' => $services, 'actions' => BookingLog::ACTIONS, 'action' => '', 'statuses' => Booking::STATUSES]);
            }
            $logs = BookingLog::query()
                ->when($q !== '', fn ($x) => $x->where(fn ($w) => $w->where('booking_code', 'like', '%' . $q . '%')->orWhere('customer_name', 'like', '%' . $q . '%')))
                ->when(array_key_exists($action, BookingLog::ACTIONS), fn ($x) => $x->where('action', $action))
                ->when($from, fn ($x) => $x->whereDate('created_at', '>=', $from))
                ->when($to, fn ($x) => $x->whereDate('created_at', '<=', $to))
                ->orderByDesc('created_at')->orderByDesc('id')->paginate(20)->withQueryString();

            return view('admin.booking-history.index', ['tab' => 'log', 'logs' => $logs, 'services' => $services, 'actions' => BookingLog::ACTIONS, 'action' => $action, 'statuses' => Booking::STATUSES]);
        }

        $status = (string) $r->query('status', '');
        $counts = (clone $this->base($r))->selectRaw('status, count(*) as c')->groupBy('status')->pluck('c', 'status');
        $stats = [
            'total' => (int) $counts->sum(),
            'by' => collect(Booking::STATUSES)->mapWithKeys(fn ($s) => [$s => (int) ($counts[$s] ?? 0)])->all(),
            'rescheduled' => (clone $this->base($r))->where('reschedule_count', '>', 0)->count(),
        ];

        $list = $this->base($r)->with($logReady ? ['service', 'logs'] : ['service'])
            ->when(in_array($status, Booking::STATUSES, true), fn ($x) => $x->where('status', $status));

        if ($r->query('ekspor')) {
            return $this->export($list->orderByDesc('date')->orderByDesc('id')->get(), $r);
        }

        return view('admin.booking-history.index', [
            'tab' => 'booking', 'bookings' => $list->orderByDesc('updated_at')->orderByDesc('id')->paginate(12)->withQueryString(),
            'services' => $services, 'statuses' => Booking::STATUSES, 'status' => $status, 'stats' => $stats,
        ]);
    }

    private function export($rows, Request $r)
    {
        $fmt = fn ($d) => $d ? $d->format('d-m-Y H:i') : '';

        return XlsxExport::make('Riwayat Jasa')
            ->banner('Riwayat Jasa Clover', 'Dicetak ' . now()->format('d/m/Y H:i') . '  ·  ' . $rows->count() . ' pemesanan sesuai filter')
            ->summary(collect(Booking::STATUSES)->map(fn ($s) => [$s, $rows->where('status', $s)->count(), 'int'])->prepend(['Total pemesanan', $rows->count(), 'int'])->values()->all())
            ->table([
                ['label' => 'Kode', 'width' => 20],
                ['label' => 'Dibuat', 'width' => 18],
                ['label' => 'Pelanggan', 'width' => 24],
                ['label' => 'WhatsApp', 'width' => 18],
                ['label' => 'Layanan', 'width' => 26],
                ['label' => 'Tanggal Kunjungan', 'width' => 18],
                ['label' => 'Jam', 'width' => 16],
                ['label' => 'Luas (m²)', 'width' => 12, 'type' => 'int'],
                ['label' => 'Status', 'width' => 22],
                ['label' => 'Jadwal Ulang (x)', 'width' => 14, 'type' => 'int'],
                ['label' => 'Dibatalkan Pada', 'width' => 18],
                ['label' => 'Alasan Batal', 'width' => 30],
                ['label' => 'Riwayat Singkat', 'width' => 60],
            ], $rows->map(fn (Booking $b) => [
                $b->code, $fmt($b->created_at), $b->name, $b->whatsapp, $b->service_name, $b->date->format('d-m-Y'), $b->time,
                (int) $b->area, $b->status, (int) $b->reschedule_count, $fmt($b->cancelled_at), (string) $b->cancel_reason,
                collect($b->timeline())->map(fn ($t) => $t['at']->format('d/m H:i') . ' ' . $t['title'])->implode(' → '),
            ])->all(), false)
            ->download('riwayat-jasa-clover-' . now()->format('Ymd-His'), $r->string('format')->toString());
    }
}
