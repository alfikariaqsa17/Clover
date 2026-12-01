<?php

namespace App\Http\Controllers;

use App\Models\Plant;
use App\Models\PlantProblem;
use Illuminate\Http\Request;

class PlantGuideController extends Controller
{
    public function index(Request $r)
    {
        $q = Plant::query();
        $s = trim((string) $r->query('q', ''));
        if ($s !== '') {
            $q->where(fn ($w) => $w->where('name', 'like', '%' . $s . '%')->orWhere('latin_name', 'like', '%' . $s . '%'));
        }
        if (in_array($r->query('cahaya'), ['rendah', 'sedang', 'tinggi'], true)) {
            $q->where('light_level', $r->query('cahaya'));
        }
        if (in_array($r->query('perawatan'), ['mudah', 'sedang', 'sulit'], true)) {
            $q->where('care_level', $r->query('perawatan'));
        }

        return view('guide.index', ['plants' => $q->orderBy('name')->paginate(12)->withQueryString()]);
    }

    public function show(Plant $plant)
    {
        $plant->load(['products' => fn ($q) => $q->where('is_active', true)->with('images')]);

        return view('guide.show', ['plant' => $plant, 'problems' => PlantProblem::where('is_active', true)->orderBy('sort_order')->take(4)->get()]);
    }

    public function finder(Request $r)
    {
        $results = null;
        $total = 0;
        $seed = 0;
        $input = $r->only(['cahaya', 'pengalaman', 'ruang', 'siram', 'hewan']);

        if ($r->has('cahaya')) {
            $r->validate([
                'cahaya' => 'required|in:rendah,sedang,tinggi',
                'pengalaman' => 'required|in:pemula,menengah,mahir',
                'ruang' => 'nullable|string|max:30',
                'siram' => 'nullable|in:jarang,rutin',
                'v' => 'nullable|integer',
            ]);

            $levels = ['rendah' => 0, 'sedang' => 1, 'tinggi' => 2];
            $allowed = ['pemula' => ['mudah'], 'menengah' => ['mudah', 'sedang'], 'mahir' => ['mudah', 'sedang', 'sulit']][$r->input('pengalaman')];
            $wantLight = $levels[$r->input('cahaya')];
            // "Benih" variasi: setiap pencarian baru mengacak urutan di antara tanaman yang sama-sama cocok,
            // sedangkan tautan "rekomendasi lain" membawa benih baru. Benih yang sama selalu memberi hasil yang sama.
            $seed = $r->filled('v') ? (int) $r->input('v') : random_int(1, 999999);

            $candidates = Plant::with(['products' => fn ($q) => $q->where('is_active', true)->with('images')])->get()
                ->map(function (Plant $p) use ($levels, $allowed, $wantLight, $r, $seed) {
                    $diff = abs(($levels[$p->light_level] ?? 1) - $wantLight);
                    if ($diff > 1 || ! in_array($p->care_level, $allowed, true)) {
                        return null;
                    }
                    if ($r->boolean('hewan') && $p->pet_safe !== true) {
                        return null;
                    }
                    $score = $diff === 0 ? 3 : 1;
                    $why = [$diff === 0 ? 'Cocok dengan intensitas cahaya ruangan Anda' : 'Masih toleran pada cahaya ruangan Anda'];
                    if ($r->filled('ruang') && in_array($r->input('ruang'), $p->placement_list, true)) {
                        $score += 2;
                        $why[] = 'Cocok untuk ' . $r->input('ruang');
                    }
                    if ($r->input('siram') === 'jarang' && $p->water_days >= 10) {
                        $score++;
                        $why[] = 'Jarang perlu disiram';
                    }
                    if ($r->input('siram') === 'rutin' && $p->water_days <= 4) {
                        $score++;
                        $why[] = 'Sesuai jadwal siram rutin';
                    }
                    if ($r->boolean('hewan')) {
                        $why[] = 'Aman untuk hewan peliharaan';
                    }
                    // Sedikit nilai tambah bila tanamannya tersedia untuk dibeli, dan bila tingkat perawatannya
                    // persis setara pengalaman (bukan sekadar "boleh").
                    if ($p->products->isNotEmpty()) {
                        $score += 0.5;
                    }
                    if (($r->input('pengalaman') === 'pemula' && $p->care_level === 'mudah')
                        || ($r->input('pengalaman') === 'mahir' && $p->care_level !== 'mudah')) {
                        $score += 0.5;
                        $why[] = $r->input('pengalaman') === 'pemula' ? 'Mudah dirawat untuk pemula' : 'Menantang untuk perawat berpengalaman';
                    }
                    // Variasi deterministik per benih (0 – 2 poin): tanaman dengan skor berdekatan bergantian muncul.
                    $jitter = (crc32($seed . '-' . $p->id) % 1000) / 1000 * 2;
                    $p->score = $score;
                    $p->rank = $score + $jitter;
                    $p->why = $why;

                    return $p;
                })->filter();

            $total = $candidates->count();
            $results = $candidates->sortByDesc('rank')->values()->take(12);
        }

        return view('guide.finder', compact('results', 'input', 'total', 'seed'));
    }

    public function health()
    {
        return view('guide.health', ['problems' => PlantProblem::where('is_active', true)->orderBy('sort_order')->get()]);
    }
}
