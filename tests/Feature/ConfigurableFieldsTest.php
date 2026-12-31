<?php

namespace Tests\Feature;

use App\Models\FormDefinition;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ConfigurableFieldsTest extends TestCase
{
    use RefreshDatabase;

    public function test_builder_settings_are_enforced_and_all_attachments_are_preserved(): void
    {
        Mail::fake();
        Http::fake();
        Storage::fake('local');
        Storage::fake('public');
        $this->actingAs(User::factory()->create());
        $form = FormDefinition::create([
            'form_id' => 'example', 'title_en' => 'Example', 'title_ar' => 'مثال',
            'slug' => 'example', 'access_token' => 'test-token', 'visibility' => 'private',
        ]);
        $section = $form->sections()->create(['title_en' => 'Details', 'title_ar' => 'تفاصيل']);
        $add = function ($type, $config) use ($form, $section) {
            $this->postJson(route('admin.forms.fields.store', $form), [
                'field_type' => $type, 'is_required' => true, 'is_active' => true,
                'section_id' => $section->id, 'label_en' => 'Example', 'label_ar' => 'مثال',
            ] + $config)->assertOk();

            return $section->fields()->max('id');
        };
        $date = $add('date', ['validation_rules' => ['date_mode' => 'any']]);
        $past = $add('date', ['validation_rules' => ['date_mode' => 'past']]);
        $choices = ['validation_rules' => ['allow_other' => true], 'options' => [
            ['value' => 'a', 'label_en' => 'A', 'label_ar' => 'أ'],
        ]];
        $radio = $add('radio', $choices);
        $multi = $add('checkbox_group', $choices);
        $file = $add('file', ['file_config' => ['max_files' => 5, 'max_size_mb' => 20, 'accepted_types' => ['pdf']]]);
        $this->get($form->publicUrl())->assertOk()->assertDontSee('Membership Application');
        $answers = [$date => [now()->addYear()->toDateString()], $past => [today()->toDateString()],
            $radio => ['__other__'], $multi => [['a', '__other__']]];
        $other = [$radio => ['Custom'], $multi => ['اختبار']];
        $pdf = fn ($size = 10) => UploadedFile::fake()->create('copy.pdf', $size, 'application/pdf');
        $post = fn ($files, $values, $custom) => $this->post($form->publicUrl(), [
            'answers' => $values, 'other' => $custom, 'files' => [$file => [$files]],
        ]);
        $post([$pdf()], $answers, [])->assertSessionHasErrors("answers.$radio.0");
        $post([$pdf()], [$past => $answers[$date]] + $answers, $other)->assertSessionHasErrors("answers.$past.0");
        $post([], $answers, $other)->assertSessionHasErrors("files.$file.0");
        $post(array_fill(0, 6, $pdf()), $answers, $other)->assertSessionHasErrors("files.$file.0");
        $post([$pdf(), $pdf(20481)], $answers, $other)->assertSessionHasErrors("files.$file.0.1");
        $this->travel(2)->minutes();
        $post([$pdf(), UploadedFile::fake()->create('x.txt', 1, 'text/plain')], $answers, $other)
            ->assertSessionHasErrors("files.$file.0.1");
        $this->assertSame(0, $form->submissions()->count());
        $post([$pdf(20480), $pdf(), $pdf(), $pdf(), $pdf()], $answers, $other)->assertSessionHasNoErrors();
        $row = $form->submissions()->sole();
        $this->assertSame('Custom', $row->answerFor($radio));
        $this->assertSame(['a', 'اختبار'], json_decode($row->answerFor($multi), true));
        $this->assertCount(5, $row->uploads);
        foreach ($row->uploads as $upload) {
            Storage::disk('local')->assertExists($upload->file_path);
            Storage::disk('public')->assertMissing($upload->file_path);
            $this->get($upload->url())->assertDownload('copy.pdf');
        }
        $zip = $this->get(route('admin.submissions.exportZip', ['form_id' => $form->form_id]))
            ->assertDownload()->getFile()->getPathname();
        $archive = new \ZipArchive;
        $this->assertTrue($archive->open($zip));
        $this->assertSame(6, $archive->numFiles);
        $archive->close();
        unlink($zip);
    }
}
