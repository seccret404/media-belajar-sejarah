<?php

namespace App\Http\Controllers\Siswa;

use App\Http\Controllers\Controller;
use App\Models\HistoryUser;
use App\Models\Modul;
use App\Services\Grading\GradingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Throwable;

class KuisController extends Controller
{
    protected const int JUMLAH_SOAL = 5;

    protected const string REVIEW_GAGAL =
        'Penilaian otomatis gagal diproses. Jawaban ini perlu ditinjau ulang oleh guru.';

    public function create(Modul $modul): Response|RedirectResponse
    {
        $userId = (int) Auth::id();

        $rows = $this->attemptRows($userId, $modul);

        if ($rows->isNotEmpty()) {
            if ($rows->contains(
                fn (HistoryUser $row) => $row->jawaban !== null
            )) {
                return redirect()->route('siswa.modul.show', $modul);
            }
        } else {
            $kuisIds = $modul->kuis()
                ->inRandomOrder()
                ->limit(self::JUMLAH_SOAL)
                ->pluck('id');

            foreach ($kuisIds as $kuisId) {
                HistoryUser::create([
                    'id_user' => $userId,
                    'id_modul' => $modul->id,
                    'id_kuis' => $kuisId,
                ]);
            }

            $rows = $this->attemptRows($userId, $modul);
        }

        return Inertia::render('siswa/kuis-take', [
            'modul' => $modul->only([
                'id',
                'nama_modul',
            ]),
            'soal' => $rows->map(fn (HistoryUser $row) => [
                'id' => $row->kuis->id,
                'soal' => $row->kuis->soal,
            ])->values(),
        ]);
    }

    public function store(
        Request $request,
        Modul $modul,
        GradingService $gradingService
    ): RedirectResponse {
        $userId = (int) Auth::id();

        $rows = $this->attemptRows($userId, $modul);

        abort_if(
            $rows->isEmpty(),
            409,
            'Kuis belum diambil. Silakan ambil kuis kembali.'
        );

        abort_if(
            $rows->contains(
                fn (HistoryUser $row) => $row->jawaban !== null
            ),
            409,
            'Kuis ini sudah dikumpulkan sebelumnya.'
        );

        $validated = $request->validate([
            'jawaban' => ['nullable', 'array'],
            'jawaban.*' => ['nullable', 'string'],
        ]);

        $jawaban = collect($validated['jawaban'] ?? []);

        /*
         * 1. Simpan semua jawaban siswa terlebih dahulu.
         * Tidak ada request NVIDIA di dalam transaksi database.
         */
        DB::transaction(function () use ($rows, $jawaban) {
            foreach ($rows as $row) {
                $jawabanSiswa = (string) $jawaban->get(
                    $row->id_kuis,
                    ''
                );

                $row->update([
                    'jawaban' => $jawabanSiswa,
                    'review_ai' => null,
                ]);
            }
        });

        /*
         * 2. Proses feedback setiap soal secara independen.
         */
        $jumlahBerhasil = 0;
        $jumlahGagal = 0;

        foreach ($rows as $row) {
            $jawabanSiswa = (string) $jawaban->get(
                $row->id_kuis,
                ''
            );

            try {
                $hasil = $gradingService->grade(
                    $row->kuis,
                    $jawabanSiswa
                );

                $review = trim($hasil->review);

                if ($review === '') {
                    throw new RuntimeException(
                        'Feedback AI menghasilkan teks kosong.'
                    );
                }

                $row->update([
                    'review_ai' => $review,
                ]);

                $jumlahBerhasil++;
            } catch (Throwable $e) {
                $jumlahGagal++;

                Log::error('Feedback AI gagal diproses.', [
                    'history_user_id' => $row->id,
                    'kuis_id' => $row->id_kuis,
                    'modul_id' => $modul->id,
                    'error' => $e->getMessage(),
                ]);

                /*
                 * Simpan pesan fallback agar guru tahu
                 * bahwa feedback perlu ditinjau.
                 */
                $row->update([
                    'review_ai' => self::REVIEW_GAGAL,
                ]);
            }
        }

        /*
         * 3. Berikan notifikasi berdasarkan hasil seluruh soal.
         */
        if ($jumlahGagal > 0) {
            Inertia::flash('toast', [
                'type' => 'warning',
                'message' => "Kuis berhasil dikumpulkan. {$jumlahBerhasil} feedback berhasil dibuat dan {$jumlahGagal} perlu ditinjau guru.",
            ]);
        } else {
            Inertia::flash('toast', [
                'type' => 'success',
                'message' => 'Kuis berhasil dikumpulkan dan seluruh feedback AI telah tersedia.',
            ]);
        }

        return redirect()->route(
            'siswa.modul.show',
            $modul
        );
    }

    /**
     * @return Collection<int, HistoryUser>
     */
    protected function attemptRows(
        int $userId,
        Modul $modul
    ): Collection {
        return HistoryUser::query()
            ->where('id_user', $userId)
            ->where('id_modul', $modul->id)
            ->orderBy('id')
            ->with('kuis')
            ->get();
    }
}
