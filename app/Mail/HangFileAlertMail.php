<?php

namespace App\Mail;

use App\Filament\Resources\HangingAttachedFileResource;
use App\Models\AttachedFile;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Collection;

/**
 * 添付処理ハングの監視アラートメール（Issue #283）。
 *
 * テナント横断の運用通知であり、受信者は AnonymousNotifiable になる。
 * カテゴリ別件数と、代表レコードの一覧を本文に載せる。
 *
 * ShouldQueue を実装しない（#283 第 3 版）。MailChannel は Mailable を同期送信する
 * ため効かず、sendNow（送信確認後に dedup を付ける）を使う理由と読み手を混乱させる。
 */
class HangFileAlertMail extends Mailable
{
    /**
     * カテゴリ別の検出件数。
     *
     * @var array<string, int>
     */
    public array $counts;

    /**
     * 通知対象の代表レコード。
     *
     * @var Collection<int, AttachedFile>
     */
    public Collection $rows;

    public int $hiddenCount;

    public int $totalCount;

    /** 管理画面（ハングファイル一覧）の URL。 */
    public string $adminUrl;

    /**
     * @param  array<string, int>  $counts
     * @param  Collection<int, AttachedFile>  $rows
     */
    public function __construct(array $counts, Collection $rows, int $hiddenCount = 0)
    {
        $this->counts = $counts;
        $this->rows = $rows;
        $this->hiddenCount = $hiddenCount;
        $this->totalCount = array_sum($counts);
        $this->adminUrl = HangingAttachedFileResource::getUrl('index');
    }

    /** Get the message envelope. */
    public function envelope(): Envelope
    {
        $appName = config('app.name', 'LedgerLeap');

        return new Envelope(
            subject: __('ledger.mail.subject.hang_file_alert', ['appName' => $appName, 'count' => $this->totalCount]),
        );
    }

    /** Get the message content definition. */
    public function content(): Content
    {
        return new Content(
            markdown: 'mail.hang-file-alert',
            with: [
                'counts' => $this->counts,
                'rows' => $this->rows,
                'hiddenCount' => $this->hiddenCount,
                'totalCount' => $this->totalCount,
                'adminUrl' => $this->adminUrl,
            ],
        );
    }

    /** Get the attachments for the message. */
    public function attachments(): array
    {
        return [];
    }
}
