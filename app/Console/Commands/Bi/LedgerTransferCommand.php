<?php

namespace App\Console\Commands\Bi;

use App\Models\Folder;
use App\Models\LedgerDefine;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Bi\LedgerTransferSettingService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Command;

/**
 * IMP-06c 手順 1、2、9: 台帳を転送の対象にするか、どの分類で送るかを切り替える。
 *
 * 切り替えの画面は別のチケットで作る（2026-09-25 のユーザー判断）。それまでは
 * 管理者がこのコマンドで操作する。画面を作るときも LedgerTransferSettingService を呼ぶ。
 *
 * --as で実行者の利用者を指定させる。サービスがその利用者の manage_ledger_transfer 権限を
 * 確かめ、実行者として活動記録に残す。コマンドは HTTP の認可を通らないため、
 * 実行者を指定しないまま切り替えられる経路を作らない。
 *
 * テナントを第 1 引数に取り、本体を $tenant->run() の中で動かす（設計書 §4.12 と同じ理由）。
 */
class LedgerTransferCommand extends Command
{
    protected $signature = 'bi:ledger-transfer
        {tenant : テナント ID}
        {--as= : 実行者の利用者（メールアドレスか ID）。manage_ledger_transfer の権限が要る}
        {--folder= : 転送の既定を切り替えるフォルダ ID}
        {--define= : 転送または分類を切り替える台帳定義 ID}
        {--state= : on / off / inherit（inherit は親に従う）}
        {--pattern= : 台帳定義の分類（例: 点検型）。--define と併せて使う}
        {--clear-pattern : 台帳定義の分類を外す}
        {--list : 転送の対象になっている台帳定義を一覧する}';

    protected $description = 'IMP-06c: 台帳の転送の対象と分類を切り替える';

    public function handle(LedgerTransferSettingService $settings): int
    {
        $tenant = Tenant::find($this->argument('tenant'));
        if (! $tenant) {
            $this->error("テナント [{$this->argument('tenant')}] が見つかりません。");

            return self::FAILURE;
        }

        return $tenant->run(function () use ($settings) {
            if ($this->option('list')) {
                return $this->listEnabled($settings);
            }

            $actor = $this->resolveActor();
            if (! $actor) {
                return self::FAILURE;
            }

            try {
                return $this->apply($settings, $actor);
            } catch (AuthorizationException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }
        });
    }

    private function apply(LedgerTransferSettingService $settings, User $actor): int
    {
        $folderId = $this->option('folder');
        $defineId = $this->option('define');
        $state = $this->option('state');
        $pattern = $this->option('pattern');
        $clearPattern = (bool) $this->option('clear-pattern');

        if ($folderId && $defineId) {
            $this->error('--folder と --define は同時に指定できません。');

            return self::FAILURE;
        }

        if ($state === null && $pattern === null && ! $clearPattern) {
            $this->error('--state、--pattern、--clear-pattern のいずれかを指定してください。');

            return self::FAILURE;
        }

        if ($state !== null) {
            $enabled = match ($state) {
                'on' => true,
                'off' => false,
                'inherit' => null,
                default => 'invalid',
            };
            if ($enabled === 'invalid') {
                $this->error('--state は on / off / inherit のいずれかです。');

                return self::FAILURE;
            }

            if ($folderId) {
                $folder = Folder::query()->find((int) $folderId);
                if (! $folder) {
                    $this->error("フォルダ [{$folderId}] がこのテナントにありません。");

                    return self::FAILURE;
                }
                $settings->setFolderTransfer($actor, $folder, $enabled);
                $this->info("フォルダ [{$folder->id}] {$folder->title} の転送を {$state} にしました。");
            } elseif ($defineId) {
                $define = LedgerDefine::query()->find((int) $defineId);
                if (! $define) {
                    $this->error("台帳定義 [{$defineId}] がこのテナントにありません。");

                    return self::FAILURE;
                }
                $settings->setDefineTransfer($actor, $define, $enabled);
                $this->info("台帳定義 [{$define->id}] {$define->title} の転送を {$state} にしました。");
            } else {
                $this->error('--state には --folder か --define が要ります。');

                return self::FAILURE;
            }
        }

        if ($pattern !== null || $clearPattern) {
            if (! $defineId) {
                $this->error('分類は --define と併せて指定してください。');

                return self::FAILURE;
            }
            $define = LedgerDefine::query()->find((int) $defineId);
            if (! $define) {
                $this->error("台帳定義 [{$defineId}] がこのテナントにありません。");

                return self::FAILURE;
            }
            $settings->setPattern($actor, $define, $clearPattern ? null : $pattern);
            $label = $settings->patternOf($define) ?? '（なし）';
            $this->info("台帳定義 [{$define->id}] {$define->title} の分類を {$label} にしました。");
        }

        return self::SUCCESS;
    }

    private function listEnabled(LedgerTransferSettingService $settings): int
    {
        $defines = LedgerDefine::query()
            ->whereIn('id', $settings->enabledDefineIds()->all())
            ->orderBy('id')
            ->get(['id', 'title', 'folder_id']);

        $this->table(['ID', '台帳定義', 'フォルダ ID', '分類'], $defines->map(fn (LedgerDefine $define) => [
            $define->id,
            $define->title,
            $define->folder_id,
            $settings->patternOf($define) ?? '',
        ])->all());
        $this->info("転送の対象: {$defines->count()} 本");

        return self::SUCCESS;
    }

    private function resolveActor(): ?User
    {
        $as = $this->option('as');
        if (empty($as)) {
            $this->error('--as=<実行者のメールアドレスか ID> を指定してください。');

            return null;
        }

        $user = tenancy()->central(fn () => User::query()
            ->where(is_numeric($as) ? 'id' : 'email', $as)
            ->first());

        if (! $user) {
            $this->error("利用者 [{$as}] が見つかりません。");
        }

        return $user;
    }
}
