<?php

namespace Tests\Feature\Admin;

use App\Models\ContactSubmission;
use App\Models\FormDefinition;
use App\Models\FormSubmission;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_shows_each_forms_latest_submissions_and_scoped_links(): void
    {
        $this->createForm('business-visit', 'Business Visit');
        $forms = ['join-us' => 'Membership', 'business-visit' => 'Visit'];
        foreach ($forms as $formId => $name) {
            foreach ([6, 1, 5, 2, 4, 3] as $day) {
                FormSubmission::create([
                    'form_id' => $formId,
                    'display_name' => "$name Applicant $day",
                    'status' => $day <= 2 ? 'pending' : 'approved',
                    'submitted_at' => "2026-03-0$day 12:00:00",
                ]);
            }
        }
        $contact = ContactSubmission::create([
            'name' => 'Contact Message Sender',
            'email' => 'contact@example.test',
            'message' => 'Question about an event.',
        ]);

        $page = $this->actingAs(User::factory()->create())
            ->get(route('admin.dashboard'))
            ->assertOk();
        $html = $page->getContent();
        $contacts = $this->section($html, 'contacts');
        $this->assertStringContainsString($contact->name, $contacts['text']);
        $this->assertContains(route('admin.contact.show', $contact), $contacts['links']);

        foreach ($forms as $formId => $name) {
            $section = $this->section($html, 'form-'.$formId);
            preg_match_all('/'.$name.' Applicant [1-6]/', $section['text'], $matches);
            $this->assertSame([
                "$name Applicant 6", "$name Applicant 5", "$name Applicant 4",
                "$name Applicant 3", "$name Applicant 2",
            ], $matches[0]);

            $other = $name === 'Visit' ? 'Membership' : 'Visit';
            $this->assertStringNotContainsString("$other Applicant", $section['text']);
            $this->assertStringNotContainsString($contact->name, $section['text']);
            $this->assertStringNotContainsString("$name Applicant", $contacts['text']);
            $this->assertNotContains(route('admin.contact.show', $contact), $section['links']);

            $scope = ['form_id' => $formId];
            $this->assertStringContainsString('View all (6)', $section['text']);
            $this->assertStringContainsString('Pending (2)', $section['text']);
            $this->assertContains(route('admin.submissions.index', $scope), $section['links']);
            $this->assertContains(route('admin.submissions.index', $scope + ['status' => 'pending']), $section['links']);
            $this->assertContains(route('admin.submissions.export', $scope), $section['links']);
        }
    }

    public function test_dashboard_includes_empty_active_forms_and_preserves_historical_submissions(): void
    {
        $this->createForm('empty', 'Empty Active Form');
        $this->createForm('unused', 'Empty Deleted Form')->delete();
        $archived = $this->createForm('archived', 'Archived Form');
        $archived->submissions()->create(['display_name' => 'Archived Applicant', 'submitted_at' => now()]);
        $archived->delete();
        FormSubmission::create([
            'form_id' => 'legacy-form', 'display_name' => 'Legacy Applicant', 'submitted_at' => now(),
        ]);

        $page = $this->actingAs(User::factory()->create())
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertDontSee('id="form-unused"', false);

        $html = $page->getContent();
        $emptySection = $this->section($html, 'form-empty');
        $this->assertStringContainsString('Empty Active Form', $emptySection['text']);
        $this->assertStringContainsString('View all (0)', $emptySection['text']);
        $archivedSection = $this->section($html, 'form-archived');
        $this->assertStringContainsString('(deleted)', $archivedSection['text']);
        $this->assertStringContainsString('Archived Applicant', $archivedSection['text']);
        $this->assertStringContainsString('Legacy Applicant', $this->section($html, 'form-legacy-form')['text']);
    }

    private function createForm(string $id, string $title): FormDefinition
    {
        return FormDefinition::create([
            'form_id' => $id, 'slug' => $id, 'title_en' => $title, 'title_ar' => $title,
            'visibility' => FormDefinition::VISIBILITY_PRIVATE,
        ]);
    }

    private function section(string $html, string $id): array
    {
        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $query = new DOMXPath($document);
        $sections = $query->query('//section[@id="'.$id.'"]');
        $this->assertCount(1, $sections);
        $section = $sections->item(0);

        return [
            'text' => $section->textContent,
            'links' => array_map(fn ($href) => $href->nodeValue, iterator_to_array($query->query('.//a/@href', $section))),
        ];
    }
}
