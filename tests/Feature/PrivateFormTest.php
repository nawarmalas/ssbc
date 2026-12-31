<?php

namespace Tests\Feature;

use App\Models\FormDefinition;
use App\Models\FormField;
use App\Models\FormSection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class PrivateFormTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_create_private_form(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)->post('/admin/forms', [
            'title_en' => 'Board Nomination',
            'title_ar' => 'Board Nomination',
            'description_en' => 'Private form',
        ])->assertRedirect();

        $this->assertDatabaseHas('form_definitions', [
            'title_en' => 'Board Nomination',
            'visibility' => 'private',
            'is_active' => true,
        ]);
    }

    public function test_private_form_link_renders_and_submits(): void
    {
        Mail::fake();

        $form = $this->privateForm();
        $section = FormSection::create([
            'form_id' => $form->form_id,
            'title_en' => 'Details',
            'title_ar' => 'Details',
            'order_index' => 0,
        ]);
        $nameField = FormField::create([
            'section_id' => $section->id,
            'label_en' => 'Full Name',
            'label_ar' => 'Full Name',
            'field_type' => 'text',
            'is_required' => true,
            'is_active' => true,
            'order_index' => 0,
        ]);

        $this->get(route('private-forms.show', [
            'locale' => 'en',
            'form' => $form->slug,
            'token' => $form->access_token,
        ]))->assertOk()->assertSee('Board Nomination');

        $this->post(route('private-forms.store', [
            'locale' => 'en',
            'form' => $form->slug,
            'token' => $form->access_token,
        ]), [
            'answers' => [
                $nameField->id => [0 => 'Private Applicant'],
            ],
            '_repeats' => [],
        ])->assertRedirect(route('private-forms.thanks', [
            'locale' => 'en',
            'form' => $form->slug,
            'token' => $form->access_token,
        ]));

        $this->assertDatabaseHas('form_submissions', [
            'form_id' => $form->form_id,
            'display_name' => 'Private Applicant',
        ]);
    }

    public function test_private_form_invalid_or_disabled_link_returns_404(): void
    {
        $form = $this->privateForm();

        $this->get(route('private-forms.show', [
            'locale' => 'en',
            'form' => $form->slug,
            'token' => 'wrong-token',
        ]))->assertNotFound();

        $form->update(['is_active' => false]);

        $this->get(route('private-forms.show', [
            'locale' => 'en',
            'form' => $form->slug,
            'token' => $form->access_token,
        ]))->assertNotFound();
    }

    public function test_forms_list_offers_delete_only_for_private_forms(): void
    {
        $form = $this->privateForm();
        $this->actingAs(User::factory()->create());

        foreach ([true, false] as $active) {
            $form->update(['is_active' => $active]);
            $page = $this->get('/admin/forms')->assertOk()
                ->assertSeeTextInOrder([$active ? 'Disable' : 'Enable', 'Delete', 'Delete “Board Nomination”?'])
                ->assertSee('Existing submissions and uploaded files will be kept.')
                ->assertSee('action="'.route('admin.forms.destroy', $form).'"', false);
            $this->assertSame(1, substr_count($page->getContent(), 'value="DELETE"'));
        }
    }

    public function test_duplicate_names_are_reported_inline(): void
    {
        $this->privateForm();
        $this->actingAs(User::factory()->create())->from('/admin/forms')->post('/admin/forms', [
            'title_en' => ' board nomination ', 'title_ar' => 'Board Nomination',
        ])->assertRedirect('/admin/forms')->assertSessionHasErrors([
            'title_en' => 'This form name already exists.', 'title_ar' => 'This form name already exists.',
        ]);
        $this->get('/admin/forms')->assertSee('This form name already exists.');
    }

    public function test_editing_and_deleting_keeps_historical_records_separate(): void
    {
        $form = $this->privateForm();
        $url = $form->publicUrl();
        $this->actingAs(User::factory()->create())->get("/admin/forms/$form->id/builder")
            ->assertOk()->assertSee('Edit form details')->assertSee('Delete form');
        $titles = $form->only('title_en', 'title_ar');
        $this->patch("/admin/forms/$form->id", $titles + [
            'description_en' => 'Updated instructions', 'description_ar' => 'تعليمات جديدة',
        ])->assertSessionHasNoErrors();
        $this->get($url)->assertOk()->assertSee('Updated instructions');
        $this->get($form->publicUrl('ar'))->assertSee('تعليمات جديدة');
        $submission = $form->submissions()->create(['display_name' => 'Test applicant']);
        $this->delete("/admin/forms/$form->id")->assertRedirect('/admin/forms');
        $this->assertSoftDeleted($form);
        $this->get($url)->assertNotFound();
        $this->post('/admin/forms', $titles)->assertSessionHasNoErrors();
        $new = FormDefinition::where('title_en', $form->title_en)->firstOrFail();
        $this->assertNotSame($form->form_id, $new->form_id);
        $this->assertSame(0, $new->submissions()->count());
        $this->assertSame($form->id, $submission->fresh()->formDefinition->id);
        $this->get(route('admin.submissions.index'))->assertOk()->assertDontSeeText('Test applicant');
        $this->get(route('admin.submissions.index', ['form_id' => $new->form_id]))
            ->assertOk()->assertDontSeeText('Test applicant');
        $this->get(route('admin.submissions.index', ['form_id' => $form->form_id]))
            ->assertOk()->assertSeeText('Test applicant')->assertSeeText('Board Nomination (deleted)');
        $this->delete('/admin/forms/'.FormDefinition::where('form_id', 'join-us')->firstOrFail()->id)->assertForbidden();
    }

    private function privateForm(): FormDefinition
    {
        return FormDefinition::create([
            'form_id' => 'private-board-nomination',
            'slug' => 'board-nomination',
            'title_en' => 'Board Nomination',
            'title_ar' => 'Board Nomination',
            'visibility' => FormDefinition::VISIBILITY_PRIVATE,
            'access_token' => Str::random(48),
            'is_active' => true,
        ]);
    }
}
