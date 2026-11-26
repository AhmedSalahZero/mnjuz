<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/**
 * رسالة جماعية من المنصّة إلى مالك منشأة.
 *
 * ليست ShouldQueue: SendPlatformAnnouncementEmailJob يرسلها داخله فيعرف متى
 * أُرسلت فعلاً. والنصّ نصّ عادي يُهرَّب في القالب، لا HTML (CustomEmail يطبع
 * جسمه كما هو، فلا يصلح لنصّ يكتبه أحد).
 */
class PlatformAnnouncementMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $announcementTitle,
        public string $announcementBody,
        public string $companyName,
        public ?string $logoUrl,
    ) {
    }

    public function build(): self
    {
        return $this->subject($this->announcementTitle)
            ->view('emails.platform_announcement')
            ->with([
                'title' => $this->announcementTitle,
                'body' => $this->announcementBody,
                'companyName' => $this->companyName,
                'logoUrl' => $this->logoUrl,
            ]);
    }
}
