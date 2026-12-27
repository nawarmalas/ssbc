<?php

namespace App\Exports;

use App\Models\FormSection;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\StringValueBinder;

class SubmissionsExport extends StringValueBinder implements FromCollection, WithCustomValueBinder, WithEvents, WithHeadings
{
    private array $columns = [];

    private array $links = [];

    public function __construct(private Collection $submissions, ?string $formId)
    {
        $this->setNumericConversion(false);
        $forms = $formId ? [$formId] : $submissions->pluck('form_id')->unique()->all();
        $sections = FormSection::with('allFields')->whereIn('form_id', $forms)
            ->orderBy('form_id')->orderBy('order_index')->get();

        foreach ($sections as $section) {
            foreach ($section->allFields as $field) {
                if ($field->field_type === 'file') {
                    continue;
                }
                $prefix = count($forms) > 1 ? $section->form_id.' / ' : '';
                $repeats = $section->is_repeatable ? max(5, $section->max_repeats) : 1;
                for ($i = 0; $i < $repeats; $i++) {
                    $suffix = $repeats > 1 ? ' ('.($i + 1).')' : '';
                    $this->columns[] = [$field->id, $i, $prefix.$field->label_en.$suffix];
                }
            }
        }
    }

    public function headings(): array
    {
        $headers = ['ID', 'Submitted At', 'Status', 'Display Name', 'IP Address', 'Form'];
        array_push($headers, ...array_column($this->columns, 2));
        $max = $this->submissions->max(fn ($sub) => $sub->uploads->count());
        for ($i = 1; $i <= $max; $i++) {
            $headers[] = "Attachment $i";
        }

        return $headers;
    }

    public function collection(): Collection
    {
        return $this->submissions->map(function ($sub, $index) {
            $row = [
                $sub->id, $sub->submitted_at->format('Y-m-d H:i'), $sub->status,
                $sub->display_name, $sub->ip_address, $sub->form_id,
            ];
            $answers = [];
            foreach ($sub->answers as $answer) {
                $answers[$answer->field_id][$answer->repeat_index] = $answer->answer_value;
            }
            foreach ($this->columns as [$field, $repeat]) {
                $row[] = $answers[$field][$repeat] ?? null;
            }
            foreach ($sub->uploads as $upload) {
                $row[] = $upload->file_name;
                $cell = Coordinate::stringFromColumnIndex(count($row)).($index + 2);
                $this->links[$cell] = route('admin.submissions.attachment', $upload);
            }

            return $row;
        });
    }

    public function registerEvents(): array
    {
        return [AfterSheet::class => function (AfterSheet $event) {
            $sheet = $event->sheet->getDelegate();
            $sheet->freezePane('B2');
            $sheet->getDefaultColumnDimension()->setWidth(24);
            $sheet->getStyle('A1:'.$sheet->getHighestColumn().'1')->getFont()->setBold(true);
            foreach ($this->links as $cell => $url) {
                $sheet->getCell($cell)->getHyperlink()->setUrl($url);
                $font = $sheet->getStyle($cell)->getFont();
                $font->setUnderline(true)->getColor()->setRGB('0563C1');
            }
        }];
    }
}
