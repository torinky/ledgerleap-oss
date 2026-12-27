/**
 * v2 の画面（layouts/ledger-list-v2）の入口。
 * ledger-list-v2.js は Alpine.data（llRecordBody、llCardCopy）を登録する。
 * 登録は Livewire.start()（= Alpine の起動）より前に済ませる必要がある。
 * 後だと、起動時に描かれている記録の全画面と履歴で、x-data が未定義のエラーになる（#636）。
 * app.js は他の画面と共有するため触らず、v2 だけこの入口で順序を固定する。
 */
import './app-shared.js';
import './ledger-list-v2.js';
import './profile-api-keys.js';

Livewire.start();
