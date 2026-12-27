<?php

namespace App\Livewire\Traits;

use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * 台帳フォームの項目まわりの共有処理（区切りごとの列、項目単位の検証、必須の進み具合）。
 *
 * CreateColumn から動かしただけで、挙動は変えていない（#525 F4）。
 * 旧の画面（CreateColumn / ModifyColumn）と新しい画面（Ledger\V2\FormCreate / FormEdit）が同じ処理を使う。
 * 使う側は content、ledgerDefineRecord、requredColumnIds、totalRequireColumnCount、progress、
 * errorsByField、fixedFields と、HandlesValidationUX の updateValidationState を持つこと。
 */
trait HandlesLedgerFormFields
{
    protected function getGroupedColumns(): Collection
    {
        return collect($this->ledgerDefineRecord->column_define)
            ->reject(fn ($column) => $column->isHidden())
            ->groupBy(fn ($column) => $column->group ?? __('ledger.form.group_default'))
            ->sortBy(fn ($columnsInGroup) => $columnsInGroup->first()->order ?? PHP_INT_MAX);
    }

    public function updated($propertyName): void
    {
        $propertyPath = explode('.', $propertyName);
        if (count($propertyPath) < 2) {
            return;
        }
        $columnId = (int) $propertyPath[1];
        $column = $this->getColumnById($columnId);

        if (! $column) {
            return;
        }

        try {
            // 前の状態を確認 (Issue #24)
            $wasInvalid = isset($this->errorsByField[$propertyName]);

            $this->validateOnly($propertyName);

            // 成功した場合: 前がエラーなら「修正成功」としてマーク
            if ($wasInvalid) {
                $this->fixedFields[$propertyName] = true;
                $this->dispatch('field-fixed', field: $propertyName);
            } else {
                // エラーがなく、もともと成功していた場合はマークを外す（再入力時など）
                unset($this->fixedFields[$propertyName]);
            }

            $this->updateProgress();
            $this->updateContentStatusLabel($column, true);

            // バリデーション成功時: エラーバッグから該当フィールドが消えているはず
            $this->updateValidationState();
        } catch (ValidationException $e) {
            // エラーが発生した場合は成功マークを外す
            unset($this->fixedFields[$propertyName]);

            // 状態を更新 (Issue #25 改良: エラー発生時は例外から取得した最新エラーを反映)
            $this->updateValidationState($e->errors());

            // テスト環境では例外を投げ直して Livewire の assertHasErrors が機能するようにする
            if (app()->runningUnitTests()) {
                throw $e;
            }

            if (! $this->quietValidation()) {
                $this->error(__('ledger.validation.failed'), $e->getMessage());
            }
            $this->labelColor[$columnId] = 'error';
        }
    }

    public function updateProgress(): void
    {
        if (! isset($this->requredColumnIds)) {
            $this->initRequireColumns();
        }
        $rawCount = collect($this->content)->filter(function ($value, $key) {
            if (! is_array(($value))) {
                $value = trim($value);
            } else {
                $value = array_filter($value, 'strlen');
            }

            return ! empty($value) && in_array($key, $this->requredColumnIds);
        })->count();

        if ($this->totalRequireColumnCount > 0) {
            $this->progress = ($rawCount / $this->totalRequireColumnCount) * 100;
        } else {
            $this->progress = 100; // 必須項目がない場合は100%とする
        }
    }
}
