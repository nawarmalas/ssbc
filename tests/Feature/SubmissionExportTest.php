<?php

namespace Tests\Feature;

use App\Models\FormDefinition;
use App\Models\FormSubmission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;
use ZipArchive;

class SubmissionExportTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_form_has_separate_results_and_an_excel_workbook(): void
    {
        $this->actingAs(User::factory()->create());
        $cases = [
            'join-us' => ['Membership Applicant', 'Membership Code', '01234'],
            'private-a' => ['Visit Applicant', 'Visit Code', '=1+1'],
            'private-b' => ['Survey Applicant', 'Survey Code', '00023'],
        ];

        foreach ($cases as $formId => [$name, $label, $value]) {
            $form = $formId === 'join-us'
                ? FormDefinition::where('form_id', $formId)->firstOrFail()
                : FormDefinition::create([
                    'form_id' => $formId, 'slug' => $formId, 'title_en' => $label, 'title_ar' => $label,
                    'visibility' => FormDefinition::VISIBILITY_PRIVATE,
                ]);
            $section = $form->sections()->create(['title_en' => 'Info', 'title_ar' => 'Info']);
            $field = $section->allFields()->create(['field_type' => 'text', 'label_en' => $label, 'label_ar' => $label]);
            $row = $form->submissions()->create(['display_name' => $name, 'submitted_at' => now()]);
            $row->answers()->create(['field_id' => $field->id, 'answer_value' => $value]);
        }

        $formsPage = $this->get(route('admin.forms.index'))->assertOk();
        foreach ($cases as $formId => [$name, $label, $value]) {
            $scope = ['form_id' => $formId];
            $parameters = $formId === 'join-us' ? [] : $scope;
            $formsPage->assertSee('href="'.route('admin.submissions.index', $scope).'"', false)
                ->assertSee('href="'.route('admin.submissions.export', $scope).'"', false);
            $page = $this->get(route('admin.submissions.index', $parameters))
                ->assertOk()
                ->assertSeeText($name)
                ->assertSee('href="'.route('admin.submissions.export', $scope).'"', false)
                ->assertSee('href="'.route('admin.submissions.exportZip', $scope).'"', false);

            foreach (array_diff_key($cases, [$formId => true]) as [$otherName]) {
                $page->assertDontSeeText($otherName);
            }

            $response = $this->get(route('admin.submissions.export', $parameters))
                ->assertDownload('ssbc-'.$formId.'-submissions-'.now()->toDateString().'.xlsx');
            $path = $response->getFile()->getPathname();
            try {
                $rows = IOFactory::load($path)->getActiveSheet()->toArray();
            } finally {
                unlink($path);
            }

            $this->assertCount(2, $rows);
            $this->assertSame($name, $rows[1][3]);
            $this->assertSame($formId, $rows[1][5]);
            $column = array_search($label, $rows[0], true);
            $this->assertNotFalse($column);
            $this->assertSame($value, $rows[1][$column]);
            foreach (array_diff_key($cases, [$formId => true]) as [, $otherLabel]) {
                $this->assertNotContains($otherLabel, $rows[0]);
            }
        }
    }

    public function test_unknown_form_cannot_view_or_export_results(): void
    {
        $this->actingAs(User::factory()->create());

        foreach (['index', 'export', 'exportZip'] as $action) {
            $this->get(route("admin.submissions.$action", ['form_id' => 'unknown-form']))->assertNotFound();
        }
    }

    public function test_filtered_exports_include_each_upload_and_restrict_downloads(): void
    {
        $disk = Storage::fake('public');
        $this->actingAs(User::factory()->create());
        $row = FormSubmission::create(['form_id' => 'private-test', 'display_name' => 'محمد', 'status' => 'approved', 'submitted_at' => '2026-03-05']);
        foreach (['one', 'two', 'missing'] as $file) {
            $path = "submissions/$row->id/$file.pdf";
            $uploads[] = $row->uploads()->create(['field_id' => 1, 'file_name' => 'CV.pdf', 'file_path' => $path, 'file_size' => 3]);
            if ($file !== 'missing') {
                $disk->put($path, $file);
            }
        }
        FormSubmission::create(['form_id' => 'private-test', 'status' => 'pending', 'submitted_at' => '2026-03-05']);
        FormSubmission::create(['form_id' => 'private-test', 'status' => 'approved', 'submitted_at' => '2026-03-01']);
        $other = FormSubmission::create(['form_id' => 'other-private-test', 'status' => 'approved', 'submitted_at' => '2026-03-05']);
        $disk->put("submissions/$other->id/other.pdf", 'other form upload');
        $other->uploads()->create([
            'field_id' => 1, 'file_name' => 'Other.pdf', 'file_path' => "submissions/$other->id/other.pdf", 'file_size' => 17,
        ]);
        FormSubmission::create(['form_id' => 'join-us', 'status' => 'approved', 'submitted_at' => '2026-03-01']);
        $scope = ['form_id' => 'private-test'];
        $filters = $scope + ['from' => '2026-03-05', 'to' => '2026-03-05', 'status' => 'approved'];
        $xlsxUrl = route('admin.submissions.export', $filters);
        $zipUrl = route('admin.submissions.exportZip', $filters);
        $name = 'ssbc-private-test-submissions-'.now()->toDateString();
        $this->get(route('admin.submissions.index', $filters))
            ->assertOk()
            ->assertSeeText('محمد')
            ->assertSee('href="'.route('admin.submissions.index', $scope).'"', false)
            ->assertSee('href="'.e($xlsxUrl).'"', false)
            ->assertSee('href="'.e($zipUrl).'"', false);
        $response = $this->get($xlsxUrl)->assertDownload("$name.xlsx");
        $path = $response->getFile()->getPathname();
        $sheet = IOFactory::load($path)->getActiveSheet();
        unlink($path);
        $this->assertSame(2, $sheet->getHighestRow());
        foreach (['G2', 'H2', 'I2'] as $index => $cell) {
            $this->assertSame('CV.pdf', $sheet->getCell($cell)->getValue());
            $this->assertSame(route('admin.submissions.attachment', $uploads[$index]), $sheet->getCell($cell)->getHyperlink()->getUrl());
        }
        $this->get($sheet->getCell('G2')->getHyperlink()->getUrl())->assertDownload('CV.pdf');
        $this->get($sheet->getCell('I2')->getHyperlink()->getUrl())->assertNotFound();

        $response = $this->get($zipUrl)->assertDownload("$name.zip");
        $path = $response->getFile()->getPathname();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $this->assertSame(4, $zip->numFiles);
        $this->assertStringStartsWith('PK', $zip->getFromName("$name.xlsx"));
        foreach (['one', 'two'] as $index => $contents) {
            $this->assertSame($contents, $zip->getFromName("$row->id - محمد/{$uploads[$index]->id} - CV.pdf"));
        }
        $this->assertStringContainsString('CV.pdf', $zip->getFromName('Missing attachments.txt'));
        $zip->close();
        unlink($path);

        $this->actingAs(User::factory()->create(['role' => 'subadmin', 'permissions' => ['news_write']]));
        $this->get($xlsxUrl)->assertForbidden();
        $this->get($zipUrl)->assertForbidden();
        $this->get($sheet->getCell('G2')->getHyperlink()->getUrl())->assertForbidden();
    }
}
