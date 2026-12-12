<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;

class SuratKeluarMail extends Mailable
{
    use Queueable, SerializesModels;

    public array $surat;
    public ?string $filePath;

    /**
     * Create a new message instance.
     */
    public function __construct(array $surat, ?string $filePath = null)
    {
        $this->surat = $surat;
        $this->filePath = $filePath;
    }

    /**
     * Get the message envelope.
     */
    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Surat Keluar Resmi: ' . ($this->surat['nomor_surat'] ?? '-') . ' - ' . ($this->surat['perihal'] ?? ''),
        );
    }

    /**
     * Get the message content definition.
     */
    public function content(): Content
    {
        return new Content(
            view: 'emails.surat-keluar',
            with: [
                'surat' => $this->surat,
                'hasAttachment' => $this->filePath && Storage::disk('public')->exists($this->filePath),
            ],
        );
    }

    /**
     * Get the attachments for the message.
     *
     * @return array<int, \Illuminate\Mail\Mailables\Attachment>
     */
    public function attachments(): array
    {
        if ($this->filePath && Storage::disk('public')->exists($this->filePath)) {
            $ext = pathinfo($this->filePath, PATHINFO_EXTENSION);
            $cleanNomor = preg_replace('/[^a-zA-Z0-9_-]/', '_', $this->surat['nomor_surat'] ?? 'Surat_Keluar');
            $filename = 'Surat_Keluar_' . $cleanNomor . ($ext ? '.' . $ext : '');

            return [
                Attachment::fromStorageDisk('public', $this->filePath)->as($filename),
            ];
        }

        return [];
    }
}
