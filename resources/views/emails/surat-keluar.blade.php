<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Surat Keluar - {{ $surat['nomor_surat'] ?? '' }}</title>
</head>
<body style="font-family: Arial, sans-serif; line-height: 1.6; color: #1f2937; background-color: #f3f4f6; margin: 0; padding: 20px;">
    <div style="max-width: 640px; margin: 0 auto; background-color: #ffffff; border-radius: 8px; overflow: hidden; border: 1px solid #e5e7eb;">
        <div style="background-color: #1e3a8a; color: #ffffff; padding: 20px 24px;">
            <h2 style="margin: 0; font-size: 18px;">SMK NEGERI 1 SADANIANG</h2>
            <p style="margin: 4px 0 0 0; font-size: 13px; color: #dbeafe;">Pemberitahuan Surat Keluar Resmi (E-SURAT)</p>
        </div>

        <div style="padding: 24px;">
            <p style="margin-top: 0;">Yth. <strong>{{ $surat['penerima_surat'] ?? 'Bapak/Ibu Penerima' }}</strong>,</p>
            <p>Dengan hormat, bersama email ini kami sampaikan surat keluar resmi dari <strong>SMK Negeri 1 Sadaniang</strong> dengan rincian sebagai berikut:</p>

            <table style="width: 100%; border-collapse: collapse; margin: 16px 0; font-size: 14px;">
                <tr>
                    <td style="padding: 8px 10px; background: #f8fafc; border: 1px solid #e2e8f0; width: 35%; font-weight: bold;">Nomor Surat</td>
                    <td style="padding: 8px 10px; border: 1px solid #e2e8f0;">{{ $surat['nomor_surat'] ?? '-' }}</td>
                </tr>
                <tr>
                    <td style="padding: 8px 10px; background: #f8fafc; border: 1px solid #e2e8f0; font-weight: bold;">Tanggal Surat</td>
                    <td style="padding: 8px 10px; border: 1px solid #e2e8f0;">{{ !empty($surat['tanggal_surat']) ? date('d/m/Y', strtotime($surat['tanggal_surat'])) : '-' }}</td>
                </tr>
                <tr>
                    <td style="padding: 8px 10px; background: #f8fafc; border: 1px solid #e2e8f0; font-weight: bold;">Tujuan</td>
                    <td style="padding: 8px 10px; border: 1px solid #e2e8f0;">{{ $surat['tujuan_surat'] ?? '-' }}</td>
                </tr>
                <tr>
                    <td style="padding: 8px 10px; background: #f8fafc; border: 1px solid #e2e8f0; font-weight: bold;">Perihal</td>
                    <td style="padding: 8px 10px; border: 1px solid #e2e8f0;"><strong>{{ $surat['perihal'] ?? '-' }}</strong></td>
                </tr>
            </table>

            @if (!empty($hasAttachment))
                <div style="background-color: #eff6ff; border-left: 4px solid #2563eb; padding: 12px 14px; margin: 16px 0; font-size: 13.5px; color: #1e3a8a;">
                    <strong>Lampiran Dokumen:</strong> Berkas surat resmi telah dilampirkan pada email ini. Silakan unduh lampiran untuk melihat dokumen lengkap.
                </div>
            @endif

            <p style="margin-bottom: 0;">Demikian surat ini kami sampaikan. Atas perhatian dan kerja samanya, kami ucapkan terima kasih.</p>
        </div>

        <div style="background-color: #f8fafc; padding: 14px 24px; border-top: 1px solid #e5e7eb; font-size: 12px; color: #6b7280;">
            Email ini dikirim otomatis oleh Sistem Informasi E-Surat SMK Negeri 1 Sadaniang.<br>
            Jalan Raya Pudak, Provinsi Kalimantan Barat, Kode Pos 78361
        </div>
    </div>
</body>
</html>
