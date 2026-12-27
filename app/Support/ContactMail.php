<?php

namespace App\Support;

/**
 * 情報オーナーへの問い合わせのメール（`mailto:`）の組み立て（#658、ADR 10）。
 *
 * 件名と本文に、識別番号とレコードへの URL を入れ、受け取った人が 1 押しで開けるようにする。
 * 文面は `内部の設計メモ` §14 の表と、承認したモックの `llMail()` に合わせる。
 * 呼ぶ側が、断面の名前や識別番号を渡す。ここは文面と URL だけを持ち、読めるかどうかは判断しない。
 */
final class ContactMail
{
    public const KIND_RECORD = 'record';

    public const KIND_DEFINE = 'define';

    public const KIND_FOLDER = 'folder';

    public const KIND_LIST = 'list';

    private const KIND_WORD = [
        self::KIND_RECORD => 'レコード',
        self::KIND_DEFINE => '台帳',
        self::KIND_FOLDER => 'フォルダー',
        self::KIND_LIST => '台帳リスト',
    ];

    /**
     * @param  array{kind: string, identifier?: ?string, ledgerId?: int|string|null, targetId?: int|string|null, title?: ?string, def?: ?string, name?: ?string, q?: ?string, ctx?: ?string}  $about
     *                                                                                                                                                                                                kind は record、define、folder、list。identifier は識別番号（識別番号を使わない台帳は null）、ledgerId は識別番号が無いときの URL に使う記録の ID、targetId は台帳かフォルダーの ID、
     *                                                                                                                                                                                                title は題、def は記録の台帳名、name は台帳かフォルダーの名前、q は探した番号か語、ctx は見ていたレコードの識別番号
     */
    public static function href(string $to, ?string $name, array $about, ?string $tenantId = null): string
    {
        $tenantId ??= (string) tenant()->getTenantKey();
        $kind = $about['kind'];
        $word = self::KIND_WORD[$kind];

        return 'mailto:'.$to.'?subject='.rawurlencode(self::subject($about)).'&body='.rawurlencode(implode("\r\n", self::bodyLines($name, $about, $word, $tenantId)));
    }

    /** @param  array<string, mixed>  $about */
    public static function subject(array $about): string
    {
        $kind = $about['kind'];
        $title = (string) ($about['title'] ?? '');

        if ($kind === self::KIND_RECORD) {
            $identifier = (string) ($about['identifier'] ?? '');
            $target = $identifier !== ''
                ? $identifier.($title !== '' ? ' '.$title : '')
                : (($about['def'] ?? '') !== '' ? '台帳「'.$about['def'].'」の ' : '').($title !== '' ? $title : 'レコード');
        } elseif ($kind === self::KIND_LIST) {
            $target = '台帳リスト';
        } else {
            $target = self::KIND_WORD[$kind].'「'.($about['name'] ?? '').'」';
        }

        return '【台帳の問い合わせ】'.$target;
    }

    /**
     * @param  array<string, mixed>  $about
     * @return array<int, string>
     */
    private static function bodyLines(?string $name, array $about, string $word, string $tenantId): array
    {
        $kind = $about['kind'];
        $query = (string) ($about['q'] ?? '');
        $url = self::url($about, $tenantId);

        $lines = [
            ($name !== null && $name !== '') ? $name.'様' : '',
            '',
            ($kind === self::KIND_LIST && $query !== '')
                ? '次の番号か語で探しましたが、見つかりませんでした。'
                : '次の'.$word.'について、詳しい内容を確かめたく、ご連絡しました。',
        ];

        if ($kind === self::KIND_RECORD) {
            $identifier = (string) ($about['identifier'] ?? '');
            $lines[] = $identifier !== '' ? '識別番号: '.$identifier : '識別番号: なし（この台帳は識別番号を使っていません）';
            if (($about['title'] ?? '') !== '') {
                $lines[] = '題: '.$about['title'];
            }
            if (($about['def'] ?? '') !== '') {
                $lines[] = '台帳: '.$about['def'];
            }
            $lines[] = 'レコード: '.$url;
        } else {
            if ($kind !== self::KIND_LIST) {
                $lines[] = $word.': '.($about['name'] ?? '');
            }
            if ($query !== '') {
                $lines[] = '探した番号か語: '.$query;
            }
            if (($about['ctx'] ?? '') !== '') {
                $lines[] = '見ていたレコード: '.$about['ctx'].'（'.self::lookupUrl($tenantId, (string) $about['ctx']).'）';
            }
            $lines[] = $word.'の URL: '.$url;
        }

        $lines[] = '';
        $lines[] = 'お手数ですが、ご確認をお願いします。';

        return $lines;
    }

    /**
     * 識別番号から記録へ着く URL（`/{テナント}/l/{識別番号}`）。
     * 経路名 `ledger.lookup` は、中央（`/ledgers/lookup`）とテナント（`/{tenant}/l/{query}`）の両方にあるので、名前では引かない。
     */
    private static function lookupUrl(string $tenantId, string $identifier): string
    {
        return url('/'.rawurlencode($tenantId).'/l/'.rawurlencode($identifier));
    }

    /** @param  array<string, mixed>  $about */
    private static function url(array $about, string $tenantId): string
    {
        return match ($about['kind']) {
            self::KIND_RECORD => ($about['identifier'] ?? '') !== ''
                ? self::lookupUrl($tenantId, (string) $about['identifier'])
                : route('ledger.show', ['tenant' => $tenantId, 'ledgerId' => $about['ledgerId'] ?? 0]),
            self::KIND_DEFINE => route('ledgerV2.byDefine', ['tenant' => $tenantId, 'defineId' => $about['targetId'] ?? 0]),
            self::KIND_FOLDER => route('ledgerV2.byFolder', ['tenant' => $tenantId, 'folderId' => $about['targetId'] ?? 0]),
            default => route('ledgerV2.index', ['tenant' => $tenantId]),
        };
    }
}
