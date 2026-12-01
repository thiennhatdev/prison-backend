<?php

namespace App\Exports;

use App\Models\Prisoner;
use App\Enums\RelationshipEnum;
use App\Enums\ToPhamNhanEnum;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use App\Exports\Concerns\EscapesSpreadsheetFormulas;

class PrisonerExport implements FromCollection, WithHeadings, ShouldAutoSize, WithCustomValueBinder
{
    use EscapesSpreadsheetFormulas;

    public function collection()
    {
        $data = collect();

        Prisoner::query()
            ->orderBy('prisoner_code')
            ->get()
            ->each(function ($prisoner) use ($data) {

                $phones = is_array($prisoner->phones)
                    ? $prisoner->phones
                    : [];

                    /**
                 * Tổ phạm nhân
                 */
                $toPhamNhan = $prisoner->to?->label() ?? '';

                /**
                 * Không có thân nhân
                 */
                if (empty($phones)) {
                    $data->push([
                        $prisoner->prisoner_code,
                        $prisoner->username,
                        $this->sexLabel($prisoner->prisoner_sex),
                        $prisoner->prisoner_birthday,
                        $prisoner->prisoner_address,
                        $toPhamNhan,
                        '',
                        '',
                        '',
                    ]);

                    return;
                }

                /**
                 * Có thân nhân
                 */
                foreach ($phones as $index => $phone) {

                    $data->push([
                        // Chỉ ghi thông tin phạm nhân ở dòng đầu tiên
                        $index === 0 ? $prisoner->prisoner_code : '',
                        $index === 0 ? $prisoner->username : '',
                        $index === 0 ? $this->sexLabel($prisoner->prisoner_sex) : '',
                        $index === 0 ? $prisoner->prisoner_birthday : '',
                        $index === 0 ? $prisoner->prisoner_address : '',

                        $index === 0
                            ? $toPhamNhan
                            : '',

                        $phone['name'] ?? '',

                        $this->relationshipLabel(
                            $phone['relationship'] ?? ''
                        ),

                        $phone['phone'] ?? '',
                    ]);
                }
            });

        return $data;
    }

    public function headings(): array
    {
        return [
            'Số giam',
            'Tên phạm nhân',
            'Giới tính',
            'Năm sinh',
            'Địa chỉ',
            'Tổ phạm nhân',
            'Tên thân nhân',
            'Mối quan hệ',
            'Số điện thoại',
        ];
    }

    private function relationshipLabel(?string $value): string
    {
        if (!$value) {
            return '';
        }

        foreach (RelationshipEnum::cases() as $case) {
            if ($case->value === $value) {
                return $case->label();
            }
        }

        return $value;
    }

    private function sexLabel(?string $value): string
    {
        return [
            'MALE' => 'Nam',
            'FEMALE' => 'Nữ',
        ][$value] ?? $value ?? '';
    }

    
}