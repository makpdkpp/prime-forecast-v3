<?php

namespace App\Exports;

use Illuminate\Database\Query\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;

use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;

class ProjectTableExport extends DefaultValueBinder implements FromQuery, WithCustomValueBinder, WithHeadings, WithMapping
{
    public function __construct(private Builder $projects)
    {
    }

    public function query(): Builder
    {
        return $this->projects;
    }

    public function headings(): array
    {
        return ['โครงการ', 'บริษัท', 'มูลค่า', 'สถานะโครงการ', 'โอกาสชนะ', 'ปีงบประมาณ',
            'วันเริ่ม', 'วันยื่น Bidding', 'วันเซ็นสัญญา', 'สินค้า', 'ผู้รับผิดชอบ', 'ทีม', 'หมายเหตุ', 'ผลตรวจข้อมูล'];
    }

    public function bindValue(Cell $cell, $value)
    {
        if (is_string($value)) {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }

    public function map($project): array
    {
        return [
            $project->Product_detail,
            $project->company,
            (float) $project->product_value,
            $project->step_level,
            $project->priority,
            $project->fiscalyear ? (int) $project->fiscalyear + 543 : null,
            $project->contact_start_date,
            $project->date_of_closing_of_sale,
            $project->sales_can_be_close,
            $project->product_name,
            trim(($project->nname ?? '').' '.($project->surename ?? '')),
            $project->team,
            $project->remark,
            $project->needs_review ? 'รอตรวจ' : 'ยืนยันแล้ว',
        ];
    }
}
