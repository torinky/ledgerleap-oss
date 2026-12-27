<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * 台帳フォーム v2 の日付カレンダーの配線（#531 F9 S2）。
 * 月数と位置はブラウザでしか測れないので、ここは入口の文字列だけを確かめる。
 */
class LedgerFormDatePickerWiringTest extends TestCase
{
    #[Test]
    public function the_date_field_builds_flatpickr_through_the_shared_initializer(): void
    {
        $blade = file_get_contents(dirname(__DIR__, 2).'/resources/views/livewire/ledger/v2/partials/field.blade.php');

        $this->assertStringContainsString('window.llInitDatePicker(window.flatpickr', $blade);
        $this->assertStringContainsString("__('ledger.form_v2.date_close')", $blade);
        $this->assertStringNotContainsString('matchMedia', $blade);
    }

    #[Test]
    public function the_initializer_disables_native_pickers_and_stops_escape_for_the_calendar(): void
    {
        $js = file_get_contents(dirname(__DIR__, 2).'/resources/js/ledgerFormDate.js');

        $this->assertStringContainsString('disableMobile: true', $js);
        $this->assertStringContainsString("e.key !== 'Escape'", $js);
        $this->assertStringContainsString('e.stopPropagation()', $js);
        $this->assertStringContainsString('data-ll-date-close', $js);
    }
}
