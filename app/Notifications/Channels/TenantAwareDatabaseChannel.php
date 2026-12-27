<?php

namespace App\Notifications\Channels;

use App\Providers\AppServiceProvider;
use Illuminate\Notifications\Channels\DatabaseChannel;
use Illuminate\Notifications\Notification;

/**
 * NAV-16: notifications テーブルの tenant_id 列を書き込むための DatabaseChannel 拡張。
 *
 * Laravel 標準の DatabaseChannel::buildPayload() は toDatabase() の戻り値を
 * data カラムに格納するのみで、notifications テーブルの任意カラム（tenant_id 等）を
 * 直接書き込む手段を提供しない。本クラスは buildPayload() をオーバーライドし、
 * 通知クラスが databaseTenantId() を実装している場合にその戻り値を tenant_id
 * キーとしてペイロードへ追加する。
 *
 * notifications テーブルの DatabaseNotification モデルは $guarded = [] のため、
 * create() 時にペイロード配列の任意キー（tenant_id を含む）がそのままカラムへ書き込まれる。
 *
 * AppServiceProvider で Illuminate\Notifications\Channels\DatabaseChannel::class を
 * 本クラスへバインドし、ChannelManager::createDatabaseDriver() の解決先を差し替える。
 *
 * @see AppServiceProvider::register()
 */
class TenantAwareDatabaseChannel extends DatabaseChannel
{
    /**
     * {@inheritDoc}
     */
    protected function buildPayload($notifiable, Notification $notification)
    {
        $payload = parent::buildPayload($notifiable, $notification);

        $payload['tenant_id'] = method_exists($notification, 'databaseTenantId')
            ? $notification->databaseTenantId()
            : null;

        return $payload;
    }
}
