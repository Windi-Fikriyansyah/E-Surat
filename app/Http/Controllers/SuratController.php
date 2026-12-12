<?php

namespace App\Http\Controllers;

use App\Mail\SuratKeluarMail;
use App\Models\User;
use App\Notifications\SuratMasukDisposisiNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Yajra\DataTables\Facades\DataTables;

class SuratController extends Controller
{
    /**
     * Tampilkan halaman utama data surat (Surat Masuk & Surat Keluar).
     */
    public function index(Request $request)
    {
        if (!auth()->user()?->can('surat-masuk.view') && !auth()->user()?->can('surat-keluar.view')) {
            abort(403, 'Akses terbatas. Anda tidak memiliki izin untuk melihat data surat.');
        }

        $defaultJenis = $request->query('jenis', '');
        $users = User::where('is_active', true)->orderBy('name')->get();

        return view('surat.index', compact('defaultJenis', 'users'));
    }

    /**
     * Ambil nomor agenda surat masuk berikutnya (otomatis dari 1).
     */
    public function getNextNoAgenda(): JsonResponse
    {
        $maxAgenda = DB::table('surat')
            ->where('jenis_surat', 'Masuk')
            ->max('no_agenda');

        $nextAgenda = ($maxAgenda ? intval($maxAgenda) : 0) + 1;

        return response()->json([
            'success' => true,
            'next_agenda' => $nextAgenda,
        ]);
    }

    /**
     * Ambil usulan nomor urut surat keluar berikutnya (otomatis dari 001).
     */
    public function getNextNomorKeluar(): JsonResponse
    {
        $suratKeluar = DB::table('surat')
            ->where('jenis_surat', 'Keluar')
            ->pluck('nomor_surat');

        $maxUrut = 0;
        foreach ($suratKeluar as $nomor) {
            if (preg_match('/\/(\d+)\-/i', $nomor, $matches)) {
                $num = intval($matches[1]);
                if ($num > $maxUrut) {
                    $maxUrut = $num;
                }
            } elseif (preg_match('/(\d+)/', $nomor, $matches)) {
                $num = intval($matches[1]);
                if ($num > $maxUrut && $num < 9999) {
                    $maxUrut = $num;
                }
            }
        }

        $nextUrut = str_pad($maxUrut + 1, 3, '0', STR_PAD_LEFT);

        $bulanRomawi = [
            1 => 'I', 2 => 'II', 3 => 'III', 4 => 'IV', 5 => 'V', 6 => 'VI',
            7 => 'VII', 8 => 'VIII', 9 => 'IX', 10 => 'X', 11 => 'XI', 12 => 'XII'
        ];
        $currentMonth = intval(date('n'));
        $currentRomawi = $bulanRomawi[$currentMonth] ?? 'I';

        return response()->json([
            'success' => true,
            'next_urut' => $nextUrut,
            'default_kode' => '800',
            'default_instansi' => 'SMK',
            'default_bulan' => $currentRomawi,
            'full_format' => "800/{$nextUrut}-SMK/{$currentRomawi}",
        ]);
    }

    /**
     * Load data surat untuk DataTables (AJAX POST).
     */
    public function data(Request $request): JsonResponse
    {
        $query = DB::table('surat')
            ->leftJoin('users', 'surat.user_id', '=', 'users.id')
            ->select([
                'surat.id',
                'surat.no_agenda',
                'surat.jenis_surat',
                'surat.kategori_surat_masuk',
                'surat.nomor_surat',
                'surat.tanggal_surat',
                'surat.tanggal_terima',
                'surat.asal_surat',
                'surat.penerima_surat',
                'surat.tujuan_surat',
                'surat.email_tujuan',
                'surat.tujuan_disposisi',
                'surat.perihal',
                'surat.status_disposisi',
                'surat.keterangan',
                'surat.file_arsip',
                'surat.created_at',
                'users.name as creator_name',
            ]);

        $user = auth()->user();
        $canViewMasuk = $user?->can('surat-masuk.view');
        $canViewKeluar = $user?->can('surat-keluar.view');

        return DataTables::of($query)
            ->filter(function ($query) use ($request, $canViewMasuk, $canViewKeluar) {
                // Filter permission: batasi jenis surat jika hanya diizinkan salah satu
                if ($canViewMasuk && !$canViewKeluar) {
                    $query->where('surat.jenis_surat', 'Masuk');
                } elseif (!$canViewMasuk && $canViewKeluar) {
                    $query->where('surat.jenis_surat', 'Keluar');
                }

                // Global search dari DataTables
                if ($request->filled('search.value')) {
                    $search = $request->input('search.value');
                    $query->where(function ($q) use ($search) {
                        $q->where('surat.nomor_surat', 'like', "%{$search}%")
                            ->orWhere('surat.no_agenda', 'like', "%{$search}%")
                            ->orWhere('surat.perihal', 'like', "%{$search}%")
                            ->orWhere('surat.asal_surat', 'like', "%{$search}%")
                            ->orWhere('surat.penerima_surat', 'like', "%{$search}%")
                            ->orWhere('surat.tujuan_surat', 'like', "%{$search}%");
                    });
                }

                // 1. Filter Jenis Surat (Masuk / Keluar)
                if ($request->filled('jenis_surat')) {
                    $query->where('surat.jenis_surat', $request->jenis_surat);
                }

                // 2. Filter Nomor Surat
                if ($request->filled('nomor_surat')) {
                    $query->where('surat.nomor_surat', 'like', '%' . trim($request->nomor_surat) . '%');
                }

                // 3. Filter Perihal
                if ($request->filled('perihal')) {
                    $query->where('surat.perihal', 'like', '%' . trim($request->perihal) . '%');
                }

                // 4. Filter Rentang Tanggal Surat
                if ($request->filled('tanggal_mulai')) {
                    $query->whereDate('surat.tanggal_surat', '>=', $request->tanggal_mulai);
                }
                if ($request->filled('tanggal_selesai')) {
                    $query->whereDate('surat.tanggal_surat', '<=', $request->tanggal_selesai);
                }

                // 5. Filter Status Disposisi
                if ($request->filled('status_disposisi')) {
                    $query->where('surat.status_disposisi', $request->status_disposisi);
                }

                // 6. Filter Kategori Surat Masuk
                if ($request->filled('kategori_surat_masuk')) {
                    $query->where('surat.kategori_surat_masuk', $request->kategori_surat_masuk);
                }
            })
            ->addIndexColumn()
            ->addColumn('jenis_badge', function ($row) {
                if ($row->jenis_surat === 'Masuk') {
                    $html = '<span class="badge bg-success"><i class="bi bi-box-arrow-in-down me-1"></i>Surat Masuk</span>';
                    if (!empty($row->kategori_surat_masuk)) {
                        $isDinas = $row->kategori_surat_masuk === 'Surat Masuk Dinas';
                        $catClass = $isDinas ? 'bg-light-primary text-primary border-primary' : 'bg-light-secondary text-secondary border-secondary';
                        $catLabel = $isDinas ? 'Dinas' : 'Umum';
                        $html .= '<div class="mt-1"><span class="badge border ' . $catClass . '" style="font-size: 10px;">' . e($catLabel) . '</span></div>';
                    }
                    return $html;
                }

                return '<span class="badge bg-primary"><i class="bi bi-box-arrow-up-right me-1"></i>Surat Keluar</span>';
            })
            ->editColumn('nomor_surat', function ($row) {
                if ($row->jenis_surat === 'Masuk' && $row->no_agenda) {
                    return '<div><span class="badge bg-light text-primary border font-monospace me-1 mb-1"><i class="bi bi-bookmark-fill me-1"></i>Agenda #' . e($row->no_agenda) . '</span></div>' .
                           '<strong>' . e($row->nomor_surat) . '</strong>';
                }

                return '<strong>' . e($row->nomor_surat) . '</strong>';
            })
            ->editColumn('tanggal_surat', function ($row) {
                return date('d/m/Y', strtotime($row->tanggal_surat));
            })
            ->addColumn('tujuan_display', function ($row) {
                if ($row->jenis_surat === 'Masuk') {
                    $tujuan = $row->tujuan_surat ?: $row->tujuan_disposisi ?: '-';
                    if ($row->asal_surat) {
                        return '<div><strong>Dari:</strong> ' . e($row->asal_surat) . '</div>' .
                               '<div class="text-muted small"><strong>Disposisi:</strong> ' . e($tujuan) . '</div>';
                    }
                    return '<div><strong>Disposisi:</strong> ' . e($tujuan) . '</div>';
                }

                $penerima = $row->penerima_surat ?: $row->tujuan_surat ?: '-';
                if ($row->penerima_surat && $row->tujuan_surat) {
                    return '<div><strong>Penerima:</strong> ' . e($penerima) . '</div>' .
                           '<div class="text-muted small"><strong>Tujuan:</strong> ' . e($row->tujuan_surat) . '</div>';
                }

                return '<div><strong>Penerima:</strong> ' . e($penerima) . '</div>';
            })
            ->addColumn('status_badge', function ($row) {
                if ($row->jenis_surat === 'Keluar') {
                    return '<span class="badge bg-light-primary text-primary"><i class="bi bi-send-check me-1"></i>Terkirim</span>';
                }

                $badgeClass = match ($row->status_disposisi) {
                    'Selesai' => 'bg-success',
                    'Sudah Didisposisikan' => 'bg-info text-dark',
                    default => 'bg-warning text-dark',
                };
                $status = $row->status_disposisi ?: 'Belum Didisposisikan';

                return '<span class="badge ' . $badgeClass . '">' . e($status) . '</span>';
            })
            ->addColumn('file_badge', function ($row) {
                if ($row->file_arsip && Storage::disk('public')->exists($row->file_arsip)) {
                    $ext = strtolower(pathinfo($row->file_arsip, PATHINFO_EXTENSION));
                    $icon = in_array($ext, ['jpg', 'jpeg', 'png']) ? 'bi-file-earmark-image' : 'bi-file-earmark-pdf';
                    $btnColor = in_array($ext, ['jpg', 'jpeg', 'png']) ? 'btn-outline-primary' : 'btn-outline-danger';

                    return '<div class="btn-group btn-group-sm" role="group">
                                <button type="button" class="btn ' . $btnColor . ' btn-preview-file" 
                                    data-url="' . route('surat.preview', $row->id) . '" 
                                    data-ext="' . $ext . '" 
                                    data-nomor="' . e($row->nomor_surat) . '" 
                                    title="Pratinjau Berkas">
                                    <i class="bi ' . $icon . ' me-1"></i> ' . strtoupper($ext) . '
                                </button>
                                <a href="' . route('surat.download', $row->id) . '" class="btn btn-outline-secondary" title="Unduh Berkas">
                                    <i class="bi bi-download"></i>
                                </a>
                            </div>';
                }

                return '<span class="text-muted small"><i class="bi bi-dash-circle me-1"></i>Tidak ada</span>';
            })
            ->addColumn('action', function ($row) use ($user) {
                $isMasuk = $row->jenis_surat === 'Masuk';
                $canEdit = $isMasuk 
                    ? ($user?->can('surat-masuk.edit') || $user?->can('surat-masuk.disposisi')) 
                    : $user?->can('surat-keluar.edit');
                $canDelete = $isMasuk 
                    ? $user?->can('surat-masuk.delete') 
                    : $user?->can('surat-keluar.delete');
                $canCetak = !$isMasuk && $user?->can('surat-keluar.cetak');

                $btnDetail = '<button type="button" class="btn btn-sm btn-info text-dark btn-detail me-1" 
                                data-id="' . $row->id . '" title="Lihat Detail">
                                <i class="bi bi-eye-fill"></i>
                              </button>';

                $btnCetak = '';
                if ($canCetak) {
                    $btnCetak = '<a href="' . route('surat.cetak', $row->id) . '" target="_blank" class="btn btn-sm btn-secondary me-1" title="Cetak Surat Resmi">
                                    <i class="bi bi-printer-fill"></i>
                                 </a>';
                }

                $btnEdit = '';
                if ($canEdit) {
                    $btnEdit = '<button type="button" class="btn btn-sm btn-warning text-white btn-edit me-1" 
                                    data-id="' . $row->id . '" title="Edit Surat">
                                    <i class="bi bi-pencil-square"></i>
                                </button>';
                }

                $btnDelete = '';
                if ($canDelete) {
                    $btnDelete = '<button type="button" class="btn btn-sm btn-danger btn-delete" 
                                    data-id="' . $row->id . '" 
                                    data-nomor="' . e($row->nomor_surat) . '" 
                                    data-jenis="' . e($row->jenis_surat) . '" 
                                    title="Hapus Surat">
                                    <i class="bi bi-trash-fill"></i>
                                  </button>';
                }

                return '<div class="d-flex align-items-center">' . $btnDetail . $btnCetak . $btnEdit . $btnDelete . '</div>';
            })
            ->rawColumns(['jenis_badge', 'nomor_surat', 'tujuan_display', 'status_badge', 'file_badge', 'action'])
            ->make(true);
    }

    /**
     * Ambil detail data 1 surat untuk modal detail / edit.
     */
    public function show($id): JsonResponse
    {
        $surat = DB::table('surat')
            ->leftJoin('users', 'surat.user_id', '=', 'users.id')
            ->where('surat.id', $id)
            ->select([
                'surat.*',
                'users.name as creator_name',
            ])
            ->first();

        if (! $surat) {
            return response()->json([
                'success' => false,
                'message' => 'Data surat tidak ditemukan.',
            ], 404);
        }

        $user = auth()->user();
        $isRecipient = ($surat->tujuan_user_id && $surat->tujuan_user_id == $user?->id);

        if ($surat->jenis_surat === 'Masuk' && ! $user?->can('surat-masuk.view') && ! $isRecipient) {
            return response()->json([
                'success' => false,
                'message' => 'Akses terbatas. Anda tidak memiliki izin untuk melihat detail surat masuk.',
            ], 403);
        }

        if ($surat->jenis_surat === 'Keluar' && ! $user?->can('surat-keluar.view')) {
            return response()->json([
                'success' => false,
                'message' => 'Akses terbatas. Anda tidak memiliki izin untuk melihat detail surat keluar.',
            ], 403);
        }

        $fileUrl = null;
        $fileSize = null;
        $fileExt = null;
        if ($surat->file_arsip && Storage::disk('public')->exists($surat->file_arsip)) {
            $fileUrl = route('surat.preview', $surat->id);
            $bytes = Storage::disk('public')->size($surat->file_arsip);
            $fileSize = $this->formatBytes($bytes);
            $fileExt = strtolower(pathinfo($surat->file_arsip, PATHINFO_EXTENSION));
        }

        return response()->json([
            'success' => true,
            'data' => $surat,
            'file_url' => $fileUrl,
            'file_size' => $fileSize,
            'file_ext' => $fileExt,
            'download_url' => $surat->file_arsip ? route('surat.download', $surat->id) : null,
        ]);
    }

    /**
     * Halaman tersendiri untuk melihat detail lengkap surat (dari notifikasi email / web).
     */
    public function detail($id)
    {
        $surat = DB::table('surat')
            ->leftJoin('users as creator', 'surat.user_id', '=', 'creator.id')
            ->leftJoin('users as recipient', 'surat.tujuan_user_id', '=', 'recipient.id')
            ->where('surat.id', $id)
            ->select([
                'surat.*',
                'creator.name as creator_name',
                'recipient.name as recipient_name',
                'recipient.role as recipient_role',
            ])
            ->first();

        if (! $surat) {
            abort(404, 'Data surat tidak ditemukan.');
        }

        $user = auth()->user();
        $isRecipient = ($surat->tujuan_user_id && $surat->tujuan_user_id == $user?->id);

        if ($surat->jenis_surat === 'Masuk' && ! $user?->can('surat-masuk.view') && ! $isRecipient) {
            abort(403, 'Akses terbatas. Anda tidak memiliki izin untuk melihat detail surat masuk ini.');
        }

        if ($surat->jenis_surat === 'Keluar' && ! $user?->can('surat-keluar.view')) {
            abort(403, 'Akses terbatas. Anda tidak memiliki izin untuk melihat detail surat keluar ini.');
        }

        // Tandai notifikasi terkait surat ini sebagai dibaca secara otomatis (kompatibel dengan MySQL 5.5 tanpa fungsi JSON SQL)
        if ($user) {
            foreach ($user->unreadNotifications as $notification) {
                if (isset($notification->data['surat_id']) && $notification->data['surat_id'] == $surat->id) {
                    $notification->markAsRead();
                }
            }
        }

        $fileUrl = null;
        $fileSize = null;
        $fileExt = null;
        if ($surat->file_arsip && Storage::disk('public')->exists($surat->file_arsip)) {
            $fileUrl = route('surat.preview', $surat->id);
            $bytes = Storage::disk('public')->size($surat->file_arsip);
            $fileSize = $this->formatBytes($bytes);
            $fileExt = strtolower(pathinfo($surat->file_arsip, PATHINFO_EXTENSION));
        }

        $canUpdateStatus = ($surat->jenis_surat === 'Masuk') && ($user?->can('surat-masuk.disposisi') || $user?->can('surat-masuk.edit') || $isRecipient);

        return view('surat.detail', compact('surat', 'fileUrl', 'fileSize', 'fileExt', 'isRecipient', 'canUpdateStatus'));
    }

    /**
     * Pembaruan status disposisi langsung dari halaman detail surat.
     */
    public function updateStatus(Request $request, $id)
    {
        $surat = DB::table('surat')->where('id', $id)->first();
        if (! $surat) {
            return back()->with('error', 'Data surat tidak ditemukan.');
        }

        $user = auth()->user();
        $isRecipient = ($surat->tujuan_user_id && $surat->tujuan_user_id == $user?->id);

        if (! $user?->can('surat-masuk.disposisi') && ! $user?->can('surat-masuk.edit') && ! $isRecipient) {
            return back()->with('error', 'Akses terbatas. Anda tidak memiliki izin untuk memperbarui status surat ini.');
        }

        $validated = $request->validate([
            'status_disposisi' => ['required', Rule::in(['Belum Didisposisikan', 'Sudah Didisposisikan', 'Selesai'])],
        ]);

        DB::table('surat')->where('id', $id)->update([
            'status_disposisi' => $validated['status_disposisi'],
            'updated_at' => now(),
        ]);

        return back()->with('success', 'Status disposisi berhasil diperbarui menjadi "' . $validated['status_disposisi'] . '".');
    }

    /**
     * Simpan data surat baru (Masuk atau Keluar) ke database.
     */
    public function store(Request $request): JsonResponse
    {
        if ($request->input('jenis_surat') === 'Masuk') {
            if (!auth()->user()?->can('surat-masuk.create')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Akses terbatas. Anda tidak memiliki izin untuk menambah surat masuk.'
                ], 403);
            }
        } elseif ($request->input('jenis_surat') === 'Keluar') {
            if (!auth()->user()?->can('surat-keluar.create')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Akses terbatas. Anda tidak memiliki izin untuk membuat surat keluar.'
                ], 403);
            }
        }

        $validated = $request->validate([
            'jenis_surat' => ['required', Rule::in(['Masuk', 'Keluar'])],
            'kategori_surat_masuk' => [Rule::requiredIf($request->jenis_surat === 'Masuk'), 'nullable', Rule::in(['Surat Masuk Dinas', 'Surat Masuk Umum'])],
            'nomor_surat' => ['required', 'string', 'max:255', 'unique:surat,nomor_surat'],
            'tanggal_surat' => ['required', 'date'],
            'tujuan_surat' => [Rule::requiredIf($request->jenis_surat === 'Keluar'), 'nullable', 'string', 'max:255'],
            'email_tujuan' => ['nullable', 'email', 'max:255'],
            'tujuan_user_id' => [Rule::requiredIf($request->jenis_surat === 'Masuk'), 'nullable', 'exists:users,id'],
            'penerima_surat' => [Rule::requiredIf($request->jenis_surat === 'Keluar'), 'nullable', 'string', 'max:255'],
            'perihal' => ['required', 'string'],
            'keterangan' => ['nullable', 'string'],
            'file_arsip' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],

            // Khusus Surat Masuk
            'asal_surat' => [Rule::requiredIf($request->jenis_surat === 'Masuk'), 'nullable', 'string', 'max:255'],
            'tanggal_terima' => [Rule::requiredIf($request->jenis_surat === 'Masuk'), 'nullable', 'date'],
            'status_disposisi' => [Rule::requiredIf($request->jenis_surat === 'Masuk'), 'nullable', Rule::in(['Belum Didisposisikan', 'Sudah Didisposisikan', 'Selesai'])],
        ], [
            'jenis_surat.required' => 'Jenis surat wajib dipilih.',
            'jenis_surat.in' => 'Jenis surat harus Masuk atau Keluar.',
            'kategori_surat_masuk.required' => 'Kategori surat masuk wajib dipilih.',
            'kategori_surat_masuk.in' => 'Kategori surat masuk harus Surat Masuk Dinas atau Surat Masuk Umum.',
            'nomor_surat.required' => 'Nomor surat wajib diisi.',
            'nomor_surat.unique' => 'Nomor surat sudah terdaftar sebelumnya.',
            'tanggal_surat.required' => 'Tanggal surat wajib diisi.',
            'penerima_surat.required' => 'Penerima surat wajib diisi.',
            'tujuan_surat.required' => 'Tujuan surat wajib diisi untuk surat keluar.',
            'email_tujuan.email' => 'Format alamat email tujuan tidak valid.',
            'tujuan_user_id.required' => 'Tujuan / Disposisi kepada pengguna wajib dipilih untuk surat masuk.',
            'tujuan_user_id.exists' => 'Pengguna yang dipilih tidak terdaftar dalam sistem.',
            'asal_surat.required' => 'Asal surat / pengirim wajib diisi untuk surat masuk.',
            'tanggal_terima.required' => 'Tanggal terima surat wajib diisi untuk surat masuk.',
            'status_disposisi.required' => 'Status disposisi wajib dipilih untuk surat masuk.',
            'perihal.required' => 'Perihal surat wajib diisi.',
            'file_arsip.file' => 'Arsip harus berupa file.',
            'file_arsip.mimes' => 'Format file arsip harus berupa PDF, JPG, JPEG, atau PNG.',
            'file_arsip.max' => 'Ukuran file arsip maksimal 10 MB.',
        ]);

        $filePath = null;
        if ($validated['jenis_surat'] === 'Keluar' && $request->filled('generated_image')) {
            $imageData = $request->input('generated_image');
            if (preg_match('/^data:image\/(\w+);base64,/', $imageData)) {
                $imageData = substr($imageData, strpos($imageData, ',') + 1);
            }
            $decoded = base64_decode($imageData);
            if ($decoded !== false) {
                $cleanNomor = preg_replace('/[^a-zA-Z0-9_-]/', '_', $validated['nomor_surat']);
                $fileName = time() . '_Surat_Keluar_' . $cleanNomor . '.png';
                $filePath = 'surat_keluar/' . $fileName;
                Storage::disk('public')->put($filePath, $decoded);
            }
        } elseif ($request->hasFile('file_arsip')) {
            $file = $request->file('file_arsip');
            $folder = $validated['jenis_surat'] === 'Keluar' ? 'surat_keluar' : 'surat_masuk';
            $fileName = time() . '_' . preg_replace('/[^a-zA-Z0-9._-]/', '', $file->getClientOriginalName());
            $filePath = $file->storeAs($folder, $fileName, 'public');
        }

        $noAgenda = null;
        if ($validated['jenis_surat'] === 'Masuk') {
            $maxAgenda = DB::table('surat')->where('jenis_surat', 'Masuk')->max('no_agenda');
            $noAgenda = $request->filled('no_agenda') ? intval($request->input('no_agenda')) : (($maxAgenda ? intval($maxAgenda) : 0) + 1);
        }

        // Tentukan teks tujuan dan user tujuan
        $tujuanUserId = null;
        $tujuanSuratText = $validated['tujuan_surat'] ?? null;
        $targetUser = null;

        if ($validated['jenis_surat'] === 'Masuk') {
            $tujuanUserId = $request->input('tujuan_user_id');
            $targetUser = User::find($tujuanUserId);
            if ($targetUser) {
                $tujuanSuratText = $targetUser->name;
            }
        }

        $id = DB::table('surat')->insertGetId([
            'no_agenda' => $noAgenda,
            'jenis_surat' => $validated['jenis_surat'],
            'kategori_surat_masuk' => $validated['jenis_surat'] === 'Masuk' ? ($validated['kategori_surat_masuk'] ?? null) : null,
            'nomor_surat' => $validated['nomor_surat'],
            'tanggal_surat' => $validated['tanggal_surat'],
            'tanggal_terima' => $validated['jenis_surat'] === 'Masuk' ? ($validated['tanggal_terima'] ?? now()->toDateString()) : null,
            'asal_surat' => $validated['jenis_surat'] === 'Masuk' ? ($validated['asal_surat'] ?? null) : null,
            'penerima_surat' => $validated['jenis_surat'] === 'Keluar' ? ($request->input('penerima_surat') ?: null) : null,
            'tujuan_user_id' => $tujuanUserId,
            'tujuan_surat' => $tujuanSuratText,
            'email_tujuan' => $validated['jenis_surat'] === 'Keluar' ? ($validated['email_tujuan'] ?? null) : null,
            'tujuan_disposisi' => $tujuanSuratText,
            'perihal' => $validated['perihal'],
            'isi_surat' => $validated['jenis_surat'] === 'Keluar' ? ($request->input('isi_surat') ?: null) : null,
            'hari_tanggal' => $validated['jenis_surat'] === 'Keluar' ? ($request->input('hari_tanggal') ?: null) : null,
            'waktu' => $validated['jenis_surat'] === 'Keluar' ? ($request->input('waktu') ?: null) : null,
            'tempat' => $validated['jenis_surat'] === 'Keluar' ? ($request->input('tempat') ?: null) : null,
            'agenda' => $validated['jenis_surat'] === 'Keluar' ? ($request->input('agenda') ?: null) : null,
            'penutup' => $validated['jenis_surat'] === 'Keluar' ? ($request->input('penutup') ?: null) : null,
            'status_disposisi' => $validated['jenis_surat'] === 'Masuk' ? ($validated['status_disposisi'] ?? 'Belum Didisposisikan') : null,
            'keterangan' => $validated['keterangan'] ?? null,
            'file_arsip' => $filePath,
            'user_id' => auth()->id(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Kirim Notifikasi Email dan In-App Notification ke User Tujuan (khusus Surat Masuk)
        if ($validated['jenis_surat'] === 'Masuk' && $targetUser) {
            try {
                $targetUser->notify(new SuratMasukDisposisiNotification([
                    'id' => $id,
                    'nomor_surat' => $validated['nomor_surat'],
                    'no_agenda' => $noAgenda,
                    'perihal' => $validated['perihal'],
                    'asal_surat' => $validated['asal_surat'] ?? '-',
                    'tanggal_surat' => $validated['tanggal_surat'],
                    'status_disposisi' => $validated['status_disposisi'] ?? 'Belum Didisposisikan',
                ]));
            } catch (\Throwable $e) {
                Log::warning('Gagal mengirim notifikasi surat masuk: ' . $e->getMessage());
            }
        }

        // Kirim Email Otomatis beserta Lampiran ke Email Tujuan (khusus Surat Keluar)
        $emailSent = false;
        if ($validated['jenis_surat'] === 'Keluar' && !empty($validated['email_tujuan'])) {
            try {
                Mail::to($validated['email_tujuan'])->send(new SuratKeluarMail([
                    'id' => $id,
                    'nomor_surat' => $validated['nomor_surat'],
                    'tanggal_surat' => $validated['tanggal_surat'],
                    'penerima_surat' => $request->input('penerima_surat'),
                    'tujuan_surat' => $tujuanSuratText,
                    'perihal' => $validated['perihal'],
                ], $filePath));
                $emailSent = true;
            } catch (\Throwable $e) {
                Log::warning('Gagal mengirim email surat keluar: ' . $e->getMessage());
            }
        }

        $label = $validated['jenis_surat'] === 'Keluar' ? 'Surat Keluar' : 'Surat Masuk';
        $message = "{$label} berhasil ditambahkan.";
        if ($emailSent) {
            $message .= " Surat juga telah dikirim ke email {$validated['email_tujuan']}.";
        }

        return response()->json([
            'success' => true,
            'message' => $message,
            'id' => $id,
            'file_url' => $filePath ? route('surat.preview', $id) : null,
            'download_url' => $filePath ? route('surat.download', $id) : null,
            'cetak_url' => route('surat.cetak', $id),
            'jenis_surat' => $validated['jenis_surat'],
            'nomor_surat' => $validated['nomor_surat'],
        ]);
    }

    /**
     * Update data surat di database.
     */
    public function update(Request $request, $id): JsonResponse
    {
        $surat = DB::table('surat')->where('id', $id)->first();
        if (! $surat) {
            return response()->json([
                'success' => false,
                'message' => 'Data surat tidak ditemukan.',
            ], 404);
        }

        if ($surat->jenis_surat === 'Masuk' && !auth()->user()?->can('surat-masuk.edit') && !auth()->user()?->can('surat-masuk.disposisi')) {
            return response()->json([
                'success' => false,
                'message' => 'Akses terbatas. Anda tidak memiliki izin untuk mengubah surat masuk ini.',
            ], 403);
        }

        if ($surat->jenis_surat === 'Keluar' && !auth()->user()?->can('surat-keluar.edit')) {
            return response()->json([
                'success' => false,
                'message' => 'Akses terbatas. Anda tidak memiliki izin untuk mengubah surat keluar.',
            ], 403);
        }

        $validated = $request->validate([
            'jenis_surat' => ['required', Rule::in(['Masuk', 'Keluar'])],
            'kategori_surat_masuk' => [Rule::requiredIf($request->jenis_surat === 'Masuk'), 'nullable', Rule::in(['Surat Masuk Dinas', 'Surat Masuk Umum'])],
            'nomor_surat' => ['required', 'string', 'max:255', Rule::unique('surat', 'nomor_surat')->ignore($id)],
            'tanggal_surat' => ['required', 'date'],
            'tujuan_surat' => [Rule::requiredIf($request->jenis_surat === 'Keluar'), 'nullable', 'string', 'max:255'],
            'email_tujuan' => ['nullable', 'email', 'max:255'],
            'tujuan_user_id' => [Rule::requiredIf($request->jenis_surat === 'Masuk'), 'nullable', 'exists:users,id'],
            'penerima_surat' => [Rule::requiredIf($request->jenis_surat === 'Keluar'), 'nullable', 'string', 'max:255'],
            'perihal' => ['required', 'string'],
            'keterangan' => ['nullable', 'string'],
            'file_arsip' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],

            // Khusus Surat Masuk
            'asal_surat' => [Rule::requiredIf($request->jenis_surat === 'Masuk'), 'nullable', 'string', 'max:255'],
            'tanggal_terima' => [Rule::requiredIf($request->jenis_surat === 'Masuk'), 'nullable', 'date'],
            'status_disposisi' => [Rule::requiredIf($request->jenis_surat === 'Masuk'), 'nullable', Rule::in(['Belum Didisposisikan', 'Sudah Didisposisikan', 'Selesai'])],
        ], [
            'jenis_surat.required' => 'Jenis surat wajib dipilih.',
            'jenis_surat.in' => 'Jenis surat harus Masuk atau Keluar.',
            'kategori_surat_masuk.required' => 'Kategori surat masuk wajib dipilih.',
            'kategori_surat_masuk.in' => 'Kategori surat masuk harus Surat Masuk Dinas atau Surat Masuk Umum.',
            'nomor_surat.required' => 'Nomor surat wajib diisi.',
            'nomor_surat.unique' => 'Nomor surat sudah terdaftar sebelumnya.',
            'tanggal_surat.required' => 'Tanggal surat wajib diisi.',
            'penerima_surat.required' => 'Penerima surat wajib diisi.',
            'tujuan_surat.required' => 'Tujuan surat wajib diisi untuk surat keluar.',
            'email_tujuan.email' => 'Format alamat email tujuan tidak valid.',
            'tujuan_user_id.required' => 'Tujuan / Disposisi kepada pengguna wajib dipilih untuk surat masuk.',
            'tujuan_user_id.exists' => 'Pengguna yang dipilih tidak terdaftar dalam sistem.',
            'asal_surat.required' => 'Asal surat / pengirim wajib diisi untuk surat masuk.',
            'tanggal_terima.required' => 'Tanggal terima surat wajib diisi untuk surat masuk.',
            'status_disposisi.required' => 'Status disposisi wajib dipilih untuk surat masuk.',
            'perihal.required' => 'Perihal surat wajib diisi.',
            'file_arsip.file' => 'Arsip harus berupa file.',
            'file_arsip.mimes' => 'Format file arsip harus berupa PDF, JPG, JPEG, atau PNG.',
            'file_arsip.max' => 'Ukuran file arsip maksimal 10 MB.',
        ]);

        $filePath = $surat->file_arsip;
        if ($validated['jenis_surat'] === 'Keluar' && $request->filled('generated_image')) {
            if ($surat->file_arsip && Storage::disk('public')->exists($surat->file_arsip)) {
                Storage::disk('public')->delete($surat->file_arsip);
            }
            $imageData = $request->input('generated_image');
            if (preg_match('/^data:image\/(\w+);base64,/', $imageData)) {
                $imageData = substr($imageData, strpos($imageData, ',') + 1);
            }
            $decoded = base64_decode($imageData);
            if ($decoded !== false) {
                $cleanNomor = preg_replace('/[^a-zA-Z0-9_-]/', '_', $validated['nomor_surat']);
                $fileName = time() . '_Surat_Keluar_' . $cleanNomor . '.png';
                $filePath = 'surat_keluar/' . $fileName;
                Storage::disk('public')->put($filePath, $decoded);
            }
        } elseif ($request->hasFile('file_arsip')) {
            // Hapus file lama jika ada
            if ($surat->file_arsip && Storage::disk('public')->exists($surat->file_arsip)) {
                Storage::disk('public')->delete($surat->file_arsip);
            }

            $file = $request->file('file_arsip');
            $folder = $validated['jenis_surat'] === 'Keluar' ? 'surat_keluar' : 'surat_masuk';
            $fileName = time() . '_' . preg_replace('/[^a-zA-Z0-9._-]/', '', $file->getClientOriginalName());
            $filePath = $file->storeAs($folder, $fileName, 'public');
        }

        $noAgenda = $surat->no_agenda;
        if ($validated['jenis_surat'] === 'Masuk') {
            if ($request->filled('no_agenda')) {
                $noAgenda = intval($request->input('no_agenda'));
            } elseif (is_null($noAgenda)) {
                $maxAgenda = DB::table('surat')->where('jenis_surat', 'Masuk')->max('no_agenda');
                $noAgenda = ($maxAgenda ? intval($maxAgenda) : 0) + 1;
            }
        } else {
            $noAgenda = null;
        }

        // Tentukan teks tujuan dan user tujuan
        $tujuanUserId = $surat->tujuan_user_id;
        $tujuanSuratText = $validated['tujuan_surat'] ?? $surat->tujuan_surat;
        $targetUser = null;

        if ($validated['jenis_surat'] === 'Masuk') {
            $tujuanUserId = $request->input('tujuan_user_id') ?: $surat->tujuan_user_id;
            $targetUser = User::find($tujuanUserId);
            if ($targetUser) {
                $tujuanSuratText = $targetUser->name;
            }
        } else {
            $tujuanUserId = null;
        }

        DB::table('surat')->where('id', $id)->update([
            'no_agenda' => $noAgenda,
            'jenis_surat' => $validated['jenis_surat'],
            'kategori_surat_masuk' => $validated['jenis_surat'] === 'Masuk' ? ($validated['kategori_surat_masuk'] ?? null) : null,
            'nomor_surat' => $validated['nomor_surat'],
            'tanggal_surat' => $validated['tanggal_surat'],
            'tanggal_terima' => $validated['jenis_surat'] === 'Masuk' ? ($validated['tanggal_terima'] ?? null) : null,
            'asal_surat' => $validated['jenis_surat'] === 'Masuk' ? ($validated['asal_surat'] ?? null) : null,
            'penerima_surat' => $validated['jenis_surat'] === 'Keluar' ? ($request->input('penerima_surat') ?: null) : null,
            'tujuan_user_id' => $tujuanUserId,
            'tujuan_surat' => $tujuanSuratText,
            'email_tujuan' => $validated['jenis_surat'] === 'Keluar' ? ($validated['email_tujuan'] ?? null) : null,
            'tujuan_disposisi' => $tujuanSuratText,
            'perihal' => $validated['perihal'],
            'isi_surat' => $validated['jenis_surat'] === 'Keluar' ? ($request->input('isi_surat') ?: null) : null,
            'hari_tanggal' => $validated['jenis_surat'] === 'Keluar' ? ($request->input('hari_tanggal') ?: null) : null,
            'waktu' => $validated['jenis_surat'] === 'Keluar' ? ($request->input('waktu') ?: null) : null,
            'tempat' => $validated['jenis_surat'] === 'Keluar' ? ($request->input('tempat') ?: null) : null,
            'agenda' => $validated['jenis_surat'] === 'Keluar' ? ($request->input('agenda') ?: null) : null,
            'penutup' => $validated['jenis_surat'] === 'Keluar' ? ($request->input('penutup') ?: null) : null,
            'status_disposisi' => $validated['jenis_surat'] === 'Masuk' ? ($validated['status_disposisi'] ?? null) : null,
            'keterangan' => $validated['keterangan'] ?? null,
            'file_arsip' => $filePath,
            'updated_at' => now(),
        ]);

        // Kirim Notifikasi jika dialihkan ke user disposisi baru
        if ($validated['jenis_surat'] === 'Masuk' && $targetUser && $surat->tujuan_user_id != $tujuanUserId) {
            try {
                $targetUser->notify(new SuratMasukDisposisiNotification([
                    'id' => $id,
                    'nomor_surat' => $validated['nomor_surat'],
                    'no_agenda' => $noAgenda,
                    'perihal' => $validated['perihal'],
                    'asal_surat' => $validated['asal_surat'] ?? '-',
                    'tanggal_surat' => $validated['tanggal_surat'],
                    'status_disposisi' => $validated['status_disposisi'] ?? 'Belum Didisposisikan',
                ]));
            } catch (\Throwable $e) {
                Log::warning('Gagal mengirim notifikasi surat masuk: ' . $e->getMessage());
            }
        }

        // Kirim Email Otomatis jika email tujuan surat keluar baru diisi atau berubah
        $emailSent = false;
        if ($validated['jenis_surat'] === 'Keluar' && !empty($validated['email_tujuan']) && $surat->email_tujuan !== $validated['email_tujuan']) {
            try {
                Mail::to($validated['email_tujuan'])->send(new SuratKeluarMail([
                    'id' => $id,
                    'nomor_surat' => $validated['nomor_surat'],
                    'tanggal_surat' => $validated['tanggal_surat'],
                    'penerima_surat' => $request->input('penerima_surat'),
                    'tujuan_surat' => $tujuanSuratText,
                    'perihal' => $validated['perihal'],
                ], $filePath));
                $emailSent = true;
            } catch (\Throwable $e) {
                Log::warning('Gagal mengirim email surat keluar: ' . $e->getMessage());
            }
        }

        $label = $validated['jenis_surat'] === 'Keluar' ? 'Surat Keluar' : 'Surat Masuk';
        $message = "Data {$label} berhasil diperbarui.";
        if ($emailSent) {
            $message .= " Surat juga telah dikirim ke email {$validated['email_tujuan']}.";
        }

        return response()->json([
            'success' => true,
            'message' => $message,
            'id' => $id,
            'file_url' => $filePath ? route('surat.preview', $id) : null,
            'download_url' => $filePath ? route('surat.download', $id) : null,
            'cetak_url' => route('surat.cetak', $id),
            'jenis_surat' => $validated['jenis_surat'],
            'nomor_surat' => $validated['nomor_surat'],
        ]);
    }

    /**
     * Tampilan cetak surat resmi format A4 (khusus surat keluar atau cetak langsung).
     */
    public function cetak($id)
    {
        $surat = DB::table('surat')->where('id', $id)->first();
        if (! $surat) {
            abort(404, 'Data surat tidak ditemukan.');
        }

        if (!auth()->user()?->can('surat-keluar.cetak')) {
            abort(403, 'Akses terbatas. Anda tidak memiliki izin untuk mencetak surat.');
        }

        return view('surat.cetak', compact('surat'));
    }

    /**
     * Hapus data surat beserta file arsipnya.
     */
    public function destroy($id): JsonResponse
    {
        $surat = DB::table('surat')->where('id', $id)->first();
        if (! $surat) {
            return response()->json([
                'success' => false,
                'message' => 'Data surat tidak ditemukan.',
            ], 404);
        }

        if ($surat->jenis_surat === 'Masuk' && !auth()->user()?->can('surat-masuk.delete')) {
            return response()->json([
                'success' => false,
                'message' => 'Akses terbatas. Anda tidak memiliki izin untuk menghapus surat masuk.',
            ], 403);
        }

        if ($surat->jenis_surat === 'Keluar' && !auth()->user()?->can('surat-keluar.delete')) {
            return response()->json([
                'success' => false,
                'message' => 'Akses terbatas. Anda tidak memiliki izin untuk menghapus surat keluar.',
            ], 403);
        }

        // Hapus file arsip fisik jika ada
        if ($surat->file_arsip && Storage::disk('public')->exists($surat->file_arsip)) {
            Storage::disk('public')->delete($surat->file_arsip);
        }

        DB::table('surat')->where('id', $id)->delete();

        return response()->json([
            'success' => true,
            'message' => 'Data surat beserta arsipnya berhasil dihapus.',
        ]);
    }

    /**
     * Pratinjau (preview) file arsip secara inline di browser.
     */
    public function preview($id)
    {
        $surat = DB::table('surat')->where('id', $id)->first();
        if (! $surat || ! $surat->file_arsip || ! Storage::disk('public')->exists($surat->file_arsip)) {
            abort(404, 'File arsip surat tidak ditemukan.');
        }

        $user = auth()->user();
        $isRecipient = ($surat->tujuan_user_id && $surat->tujuan_user_id == $user?->id);

        if ($surat->jenis_surat === 'Masuk' && ! $user?->can('surat-masuk.view') && ! $isRecipient) {
            abort(403, 'Akses terbatas. Anda tidak memiliki izin untuk melihat arsip surat masuk.');
        }

        if ($surat->jenis_surat === 'Keluar' && ! $user?->can('surat-keluar.view')) {
            abort(403, 'Akses terbatas. Anda tidak memiliki izin untuk melihat arsip surat keluar.');
        }

        return Storage::disk('public')->response($surat->file_arsip);
    }

    /**
     * Unduh (download) file arsip surat.
     */
    public function download($id)
    {
        $surat = DB::table('surat')->where('id', $id)->first();
        if (! $surat || ! $surat->file_arsip || ! Storage::disk('public')->exists($surat->file_arsip)) {
            abort(404, 'File arsip surat tidak ditemukan.');
        }

        $user = auth()->user();
        $isRecipient = ($surat->tujuan_user_id && $surat->tujuan_user_id == $user?->id);

        if ($surat->jenis_surat === 'Masuk' && ! $user?->can('surat-masuk.view') && ! $isRecipient) {
            abort(403, 'Akses terbatas. Anda tidak memiliki izin untuk mengunduh arsip surat masuk.');
        }

        if ($surat->jenis_surat === 'Keluar' && ! $user?->can('surat-keluar.view')) {
            abort(403, 'Akses terbatas. Anda tidak memiliki izin untuk mengunduh arsip surat keluar.');
        }

        $ext = pathinfo($surat->file_arsip, PATHINFO_EXTENSION);
        $prefix = $surat->jenis_surat === 'Keluar' ? 'Surat_Keluar_' : 'Surat_Masuk_';
        $cleanNomor = preg_replace('/[^a-zA-Z0-9-_]/', '_', $surat->nomor_surat);
        $downloadName = $prefix . $cleanNomor . '.' . $ext;

        return Storage::disk('public')->download($surat->file_arsip, $downloadName);
    }

    /**
     * Helper format ukuran bytes ke string human-readable.
     */
    protected function formatBytes($bytes, $precision = 2): string
    {
        $units = ['B', 'KB', 'MB', 'GB'];
        $bytes = max($bytes, 0);
        $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
        $pow = min($pow, count($units) - 1);
        $bytes /= pow(1024, $pow);

        return round($bytes, $precision) . ' ' . $units[$pow];
    }
}
