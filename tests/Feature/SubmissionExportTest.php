<?php

namespace Tests\Feature;

use App\Models\FormSection;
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

    public function test_all_forms_keeps_answers_in_separate_columns_as_text(): void
    {
        $this->actingAs(User::factory()->create());
        foreach (['private-a' => '=1+1', 'private-b' => '00023'] as $form => $value) {
            $section = FormSection::create(['form_id' => $form, 'title_en' => 'Info', 'title_ar' => 'Info']);
            $field = $section->allFields()->create(['field_type' => 'text', 'label_en' => 'Code', 'label_ar' => 'Code']);
            $row = FormSubmission::create(['form_id' => $form, 'submitted_at' => now()]);
            $row->answers()->create(['field_id' => $field->id, 'answer_value' => $value]);
        }

        $response = $this->get('/admin/submissions/export')->assertDownload();
        $path = $response->getFile()->getPathname();
        $sheet = IOFactory::load($path)->getActiveSheet();
        unlink($path);
        $this->assertSame('private-a / Code', $sheet->getCell('G1')->getValue());
        $this->assertSame('private-b / Code', $sheet->getCell('H1')->getValue());
        $this->assertSame('=1+1', $sheet->getCell('G2')->getCalculatedValue());
        $this->assertNull($sheet->getCell('H2')->getValue());
        $this->assertNull($sheet->getCell('G3')->getValue());
        $this->assertSame('00023', $sheet->getCell('H3')->getValue());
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
        FormSubmission::create(['form_id' => 'join-us', 'status' => 'approved', 'submitted_at' => '2026-03-01']);
        $filters = '?status=approved&from=2026-03-05&to=2026-03-05';
        $this->get('/admin/submissions'.$filters)->assertOk()->assertSee('Export ZIP');
        $response = $this->get('/admin/submissions/export'.$filters)->assertDownload();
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

        $response = $this->get('/admin/submissions/export-zip'.$filters)->assertDownload();
        $path = $response->getFile()->getPathname();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $this->assertSame(4, $zip->numFiles);
        $this->assertStringStartsWith('PK', $zip->getFromIndex(0));
        foreach (['one', 'two'] as $index => $contents) {
            $this->assertSame($contents, $zip->getFromName("$row->id - محمد/{$uploads[$index]->id} - CV.pdf"));
        }
        $this->assertStringContainsString('CV.pdf', $zip->getFromName('Missing attachments.txt'));
        $zip->close();
        unlink($path);

        $this->actingAs(User::factory()->create(['role' => 'subadmin', 'permissions' => ['news_write']]));
        $this->get('/admin/submissions/export-zip')->assertForbidden();
        $this->get($sheet->getCell('G2')->getHyperlink()->getUrl())->assertForbidden();
    }
}
