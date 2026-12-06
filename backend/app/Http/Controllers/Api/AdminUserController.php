<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Mail\VerifikasiKontributorMail;
use App\Models\Naskah;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class AdminUserController extends Controller
{
    /**
     * List semua kontributor dengan pagination, search, dan filter status.
     */
    public function index(Request $request)
    {
        $search = $request->query('search');
        $status = $request->query('status');

        $query = User::where('role', 'kontributor')->latest();

        if (!empty($search)) {
            $query->where(function ($q) use ($search) {
                $q->where('nama_lengkap', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%")
                  ->orWhere('instansi', 'like', "%{$search}%")
                  ->orWhere('provinsi', 'like', "%{$search}%")
                  ->orWhere('kabupaten_kota', 'like', "%{$search}%")
                  ->orWhere('kecamatan', 'like', "%{$search}%")
                  ->orWhere('nomor_whatsapp', 'like', "%{$search}%");
            });
        }

        if (!empty($status) && in_array($status, ['pending', 'verified', 'rejected'])) {
            $query->where('status_verifikasi', $status);
        }

        $users = $query->paginate(15);

        $stats = [
            'total'    => User::where('role', 'kontributor')->count(),
            'pending'  => User::where('role', 'kontributor')->where('status_verifikasi', 'pending')->count(),
            'verified' => User::where('role', 'kontributor')->where('status_verifikasi', 'verified')->count(),
            'rejected' => User::where('role', 'kontributor')->where('status_verifikasi', 'rejected')->count(),
        ];

        $mappedUsers = $users->map(fn($u) => [
            'id'                => $u->id,
            'nama_lengkap'      => $u->nama_lengkap,
            'name'              => $u->nama_lengkap,
            'email'             => $u->email,
            'nomor_whatsapp'    => $u->nomor_whatsapp,
            'phone_number'      => $u->nomor_whatsapp,
            'instansi'          => $u->instansi,
            'provinsi'          => $u->provinsi,
            'kabupaten_kota'    => $u->kabupaten_kota,
            'kecamatan'         => $u->kecamatan,
            'status_verifikasi' => $u->status_verifikasi,
            'file_path'         => $u->file_path ?: null,
            'surat_administrasi'=> $u->file_path ?: null,
            'created_at'        => $u->created_at ? $u->created_at->toDateTimeString() : null,
        ]);

        return response()->json([
            'data'  => $mappedUsers,
            'users' => $mappedUsers,
            'meta'  => [
                'current_page' => $users->currentPage(),
                'last_page'    => $users->lastPage(),
                'total'        => $users->total(),
            ],
            'stats' => $stats,
        ]);
    }

    /**
     * Verifikasi atau tolak akun kontributor.
     */
    public function verify(Request $request, $id)
    {
        $request->validate([
            'status'        => ['required', 'in:verified,approved,rejected'],
            'catatan_admin' => ['nullable', 'string', 'max:2000'],
        ]);

        $status = ($request->status === 'approved') ? 'verified' : $request->status;
        $catatanAdmin = $request->input('catatan_admin');

        $user = User::where('role', 'kontributor')->findOrFail($id);

        // Ambil email gmail asli penerima notifikasi
        $emailTujuan = $user->email_gmail ?: $user->email;

        $emailCakrawala = null;

        if ($status === 'verified') {
            // Amankan email_gmail asli jika belum tersimpan
            if (empty($user->email_gmail)) {
                $user->email_gmail = $user->email;
            }

            // Generate email unik @cakrawala.id dari nama lengkap
            $baseSlug = Str::slug($user->nama_lengkap, '.');
            if (empty($baseSlug)) {
                $baseSlug = 'kontributor.' . $user->id;
            }

            $candidateEmail = $baseSlug . '@cakrawala.id';
            $counter = 1;

            // Pastikan email unik jika ada kontributor dengan nama sama
            while (User::where('email', $candidateEmail)->where('id', '!=', $user->id)->exists()) {
                $candidateEmail = $baseSlug . $counter . '@cakrawala.id';
                $counter++;
            }

            $emailCakrawala = $candidateEmail;
            $user->email = $emailCakrawala;
            $user->status_verifikasi = 'verified';
            $user->save();
        } else {
            if (empty($user->email_gmail)) {
                $user->email_gmail = $user->email;
            }
            $user->status_verifikasi = 'rejected';
            $user->save();
        }

        // Kirim email notifikasi ke Gmail asli kontributor
        $emailSent = false;
        $emailError = null;

        if (!empty($emailTujuan)) {
            try {
                Mail::to($emailTujuan)->send(
                    new VerifikasiKontributorMail($user, $status, $catatanAdmin, $emailCakrawala)
                );
                $emailSent = true;
            } catch (\Throwable $e) {
                Log::warning("Gagal mengirim email verifikasi ke {$emailTujuan}: " . $e->getMessage());
                $emailError = $e->getMessage();
            }
        }

        $statusText = ($status === 'verified') ? 'diverifikasi dan dibuatkan akun Cakrawala' : 'ditolak';

        return response()->json([
            'status'         => 'success',
            'message'        => "Akun kontributor '{$user->nama_lengkap}' berhasil {$statusText}.",
            'email_sent'     => $emailSent,
            'email_error'    => $emailError,
            'email_cakrawala'=> $emailCakrawala,
            'email_gmail'    => $emailTujuan,
            'user'           => [
                'id'                => $user->id,
                'nama_lengkap'      => $user->nama_lengkap,
                'email'             => $user->email,
                'email_gmail'       => $user->email_gmail,
                'status_verifikasi' => $user->status_verifikasi,
            ],
        ]);
    }

    /**
     * Hapus akun kontributor.
     * Naskah milik kontributor di-nullkan (naskah tetap tersimpan).
     */
    public function destroy($id)
    {
        $user = User::where('role', 'kontributor')->findOrFail($id);

        Naskah::where('id_kontributor', $id)->update(['id_kontributor' => null]);

        $nama = $user->nama_lengkap;
        $user->delete();

        return response()->json([
            'status'  => 'success',
            'message' => "Akun kontributor '{$nama}' berhasil dihapus.",
        ]);
    }

    /**
     * Detail satu kontributor beserta statistik naskah & chart bulanan.
     */
    public function showKontributor($id)
    {
        $user = User::where('role', 'kontributor')->findOrFail($id);

        $naskahs = Naskah::with('kategoris')->where('id_kontributor', $id)->latest('waktu_kirim')->get();

        $stats = [
            'total_dikirim' => $naskahs->count(),
            'diterima'      => $naskahs->whereIn('status_naskah', ['diterima', 'diterbitkan'])->count(),
            'ditolak'       => $naskahs->where('status_naskah', 'ditolak')->count(),
            'direvisi'      => $naskahs->where('status_naskah', 'direvisi')->count(),
        ];

        // Naskah per bulan — 6 bulan terakhir
        $months = [];
        for ($i = 5; $i >= 0; $i--) {
            $date   = Carbon::now()->subMonths($i);
            $key    = $date->format('Y-m');
            $label  = $date->format('M');
            $count  = $naskahs->filter(
                fn($n) => $n->waktu_kirim && $n->waktu_kirim->format('Y-m') === $key
            )->count();
            $months[] = ['month' => $label, 'count' => $count];
        }

        $naskahList = $naskahs->map(fn($n) => [
            'id'            => $n->id,
            'judul'         => $n->judul,
            'isi'           => $n->isi,
            'gambar_sampul' => Naskah::resolveGambarSampulUrl($n->gambar_sampul, $n->isi),
            'gambar_sampul_url' => Naskah::resolveGambarSampulUrl($n->gambar_sampul, $n->isi),
            'kategori'      => $n->kategoris->isNotEmpty() ? $n->kategoris->pluck('nama_kategori')->implode(', ') : $n->kategori,
            'kategoris'     => $n->kategoris->map(fn($k) => ['id' => $k->id, 'nama_kategori' => $k->nama_kategori, 'slug' => $k->slug])->values(),
            'status_naskah' => $n->status_naskah,
            'waktu_kirim'   => $n->waktu_kirim ? $n->waktu_kirim->toDateTimeString() : null,
            'file_path'     => $n->file_path ?: null,
        ])->values();

        $suggestedSlug = Str::slug($user->nama_lengkap, '.') ?: ('kontributor.' . $user->id);
        $suggestedEmail = $suggestedSlug . '@cakrawala.id';

        return response()->json([
            'kontributor' => [
                'id'                => $user->id,
                'nama_lengkap'      => $user->nama_lengkap,
                'name'              => $user->nama_lengkap,
                'email'             => $user->email,
                'email_gmail'       => $user->email_gmail ?: $user->email,
                'email_cakrawala_preview' => $suggestedEmail,
                'nomor_whatsapp'    => $user->nomor_whatsapp,
                'instansi'          => $user->instansi,
                'provinsi'          => $user->provinsi,
                'kabupaten_kota'    => $user->kabupaten_kota,
                'kecamatan'         => $user->kecamatan,
                'status_verifikasi' => $user->status_verifikasi,
                'file_path'         => $user->file_path ?: null,
                'foto_identitas'    => $user->foto_identitas ?: null,
                'tanda_tangan'      => $user->tanda_tangan ?: null,
                'created_at'        => $user->created_at ? $user->created_at->toDateTimeString() : null,
            ],
            'stats'            => $stats,
            'naskah_per_bulan' => $months,
            'naskahs'          => $naskahList,
        ]);
    }

    /**
     * Download dokumen pendaftaran kontributor (KTP, Surat Administrasi, Tanda Tangan).
     */
    public function downloadDocument(Request $request, $id)
    {
        $type = $request->query('type', 'ktp');
        $user = User::where('role', 'kontributor')->findOrFail($id);

        $rawPath = null;
        $prefix = 'dokumen';

        if (in_array($type, ['ktp', 'foto_identitas'])) {
            $rawPath = $user->foto_identitas;
            $prefix = 'ktp';
        } elseif (in_array($type, ['surat_administrasi', 'file_path'])) {
            $rawPath = $user->file_path;
            $prefix = 'surat_administrasi';
        } elseif (in_array($type, ['tanda_tangan', 'ttd'])) {
            $rawPath = $user->tanda_tangan;
            $prefix = 'tanda_tangan';
        }

        if (!$rawPath) {
            return response()->json(['message' => 'Dokumen belum diunggah oleh kontributor.'], 404);
        }

        $safeName = Str::slug($user->nama_lengkap, '_') ?: 'kontributor';

        // Jika path berupa URL eksternal http/https
        if (Str::startsWith($rawPath, ['http://', 'https://'])) {
            try {
                $response = Http::timeout(15)->get($rawPath);
                if ($response->successful()) {
                    $ext = pathinfo(parse_url($rawPath, PHP_URL_PATH), PATHINFO_EXTENSION) ?: 'jpg';
                    $downloadName = "{$prefix}_{$safeName}.{$ext}";
                    return response()->streamDownload(function () use ($response) {
                        echo $response->body();
                    }, $downloadName, [
                        'Content-Type' => $response->header('Content-Type') ?: 'application/octet-stream',
                        'Access-Control-Expose-Headers' => 'Content-Disposition, Content-Type',
                    ]);
                }
            } catch (\Exception $e) {
                Log::error("Gagal mendownload dokumen eksternal: " . $e->getMessage());
            }
        }

        // Bersihkan path jika tersimpan dengan prefix /storage/ atau storage/ atau public/
        $cleanPath = preg_replace('#^(public/|/public/|storage/|/storage/)+#', '', $rawPath);

        // Cari path absolut dokumen
        $fullPath = null;
        if (Storage::disk('public')->exists($cleanPath)) {
            $fullPath = Storage::disk('public')->path($cleanPath);
        } elseif (file_exists(public_path('storage/' . $cleanPath))) {
            $fullPath = public_path('storage/' . $cleanPath);
        } elseif (file_exists(storage_path('app/public/' . $cleanPath))) {
            $fullPath = storage_path('app/public/' . $cleanPath);
        } elseif (file_exists(public_path($cleanPath))) {
            $fullPath = public_path($cleanPath);
        }

        if (!$fullPath || !file_exists($fullPath)) {
            return response()->json(['message' => 'File fisik tidak ditemukan pada server.'], 404);
        }

        $extension = strtolower(pathinfo($fullPath, PATHINFO_EXTENSION));
        $downloadName = "{$prefix}_{$safeName}" . ($extension ? ".{$extension}" : '');

        return response()->download($fullPath, $downloadName, [
            'Access-Control-Expose-Headers' => 'Content-Disposition, Content-Type',
        ]);
    }

    /* ===================== ADMIN ACCOUNT CRUD ===================== */

    /**
     * List semua akun admin.
     */
    public function listAdmins()
    {
        $admins = User::where('role', 'admin')->latest()->get()->map(fn($u) => [
            'id'             => $u->id,
            'nama_lengkap'   => $u->nama_lengkap,
            'name'           => $u->nama_lengkap,
            'email'          => $u->email,
            'nomor_whatsapp' => $u->nomor_whatsapp,
            'instansi'       => $u->instansi,
            'created_at'     => $u->created_at ? $u->created_at->toDateTimeString() : null,
        ]);

        return response()->json(['data' => $admins, 'admins' => $admins]);
    }

    /**
     * Buat akun admin baru.
     */
    public function storeAdmin(Request $request)
    {
        $request->validate([
            'nama_lengkap'   => ['required', 'string', 'max:255'],
            'email'          => ['required', 'email', 'unique:users,email'],
            'password'       => ['required', 'string', 'min:6'],
            'nomor_whatsapp' => ['nullable', 'string', 'max:20'],
            'instansi'       => ['nullable', 'string', 'max:100'],
        ]);

        $user = User::create([
            'nama_lengkap'      => $request->nama_lengkap,
            'email'             => $request->email,
            'password'          => Hash::make($request->password),
            'nomor_whatsapp'    => $request->nomor_whatsapp,
            'instansi'          => $request->instansi,
            'role'              => 'admin',
            'status_verifikasi' => 'verified',
        ]);

        return response()->json([
            'status'  => 'success',
            'message' => "Akun admin '{$user->nama_lengkap}' berhasil dibuat.",
            'admin'   => [
                'id'             => $user->id,
                'nama_lengkap'   => $user->nama_lengkap,
                'email'          => $user->email,
                'nomor_whatsapp' => $user->nomor_whatsapp,
                'instansi'       => $user->instansi,
            ],
        ], 201);
    }

    /**
     * Update akun admin.
     */
    public function updateAdmin(Request $request, $id)
    {
        $user = User::where('role', 'admin')->findOrFail($id);

        $request->validate([
            'nama_lengkap'   => ['sometimes', 'required', 'string', 'max:255'],
            'email'          => ['sometimes', 'required', 'email', 'unique:users,email,' . $id],
            'password'       => ['nullable', 'string', 'min:6'],
            'nomor_whatsapp' => ['nullable', 'string', 'max:20'],
            'instansi'       => ['nullable', 'string', 'max:100'],
        ]);

        $data = $request->only(['nama_lengkap', 'email', 'nomor_whatsapp', 'instansi']);
        if ($request->filled('password')) {
            $data['password'] = Hash::make($request->password);
        }

        $user->update($data);

        return response()->json([
            'status'  => 'success',
            'message' => "Akun admin '{$user->nama_lengkap}' berhasil diperbarui.",
            'admin'   => [
                'id'             => $user->id,
                'nama_lengkap'   => $user->nama_lengkap,
                'email'          => $user->email,
                'nomor_whatsapp' => $user->nomor_whatsapp,
                'instansi'       => $user->instansi,
            ],
        ]);
    }

    /**
     * Hapus akun admin (tidak bisa hapus diri sendiri).
     */
    public function destroyAdmin($id)
    {
        $currentUser = Auth::user();

        if ($currentUser && (int) $currentUser->id === (int) $id) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Anda tidak dapat menghapus akun Anda sendiri.',
            ], 403);
        }

        $user = User::where('role', 'admin')->findOrFail($id);
        $nama = $user->nama_lengkap;
        $user->delete();

        return response()->json([
            'status'  => 'success',
            'message' => "Akun admin '{$nama}' berhasil dihapus.",
        ]);
    }
}
