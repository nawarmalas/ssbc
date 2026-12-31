<?php

namespace App\Services;

use App\Models\FormDefinition;
use App\Models\FormSubmission;
use Illuminate\Database\Eloquent\Collection;

class FormSubmissionSummary
{
    /** @return Collection<int, FormDefinition> */
    public function forms(?string $selectedFormId = null): Collection
    {
        $forms = FormDefinition::withTrashed()
            ->where(function ($query) use ($selectedFormId) {
                $query->whereNull('deleted_at')->orWhereHas('submissions');
                if ($selectedFormId !== null) {
                    $query->orWhere('form_id', $selectedFormId);
                }
            })
            ->withCount([
                'submissions',
                'submissions as pending_submissions_count' => fn ($query) => $query->where('status', 'pending'),
            ])
            ->get();

        $historicalForms = FormSubmission::whereDoesntHave('formDefinition')
            ->select('form_id')
            ->selectRaw('COUNT(*) AS submissions_count')
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS pending_submissions_count', ['pending'])
            ->groupBy('form_id')
            ->get()
            ->map(function (FormSubmission $row) {
                $form = new FormDefinition(['form_id' => $row->form_id, 'title_en' => $row->form_id]);
                $form->submissions_count = (int) $row->submissions_count;
                $form->pending_submissions_count = (int) $row->pending_submissions_count;

                return $form;
            });

        return $forms->concat($historicalForms)->sortBy('title_en')->values();
    }
}
