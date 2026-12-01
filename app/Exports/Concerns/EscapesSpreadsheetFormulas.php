<?php

namespace App\Exports\Concerns;

use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;

/**
 * Chống chèn công thức Excel (CSV/Formula Injection): chuỗi do người dùng nhập bắt đầu
 * bằng = + - @ (vd: =HYPERLINK(...)) sẽ được ghi thành chữ thường, không chạy như công thức.
 * Dùng kèm interface Maatwebsite\Excel\Concerns\WithCustomValueBinder.
 */
trait EscapesSpreadsheetFormulas
{
    public function bindValue(Cell $cell, $value): bool
    {
        if (is_string($value) && $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);

            return true;
        }

        return (new DefaultValueBinder())->bindValue($cell, $value);
    }
}
