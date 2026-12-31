<?php

namespace App\Http\Controllers\Admin;

use App\Exports\SubmissionsExport;
use App\Http\Controllers\Controller;
use App\Models\FormDefinition;
use App\Models\FormSection;
use App\Models\FormSubmission;
use App\Models\FormUpload;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;
use Mpdf\Mpdf;

class SubmissionController extends Controller
{
    private const APPLICATION_FORM_ID = 'join-us';

    public function index(Request $request)
    {
        [$formId] = $this->selectedForm($request);
        $query = $this->filteredSubmissions($request, $formId)->with('formDefinition');

        // Per-status counts for the filter pills: one grouped query sharing
        // the form/date filters, taken before the status filter narrows it.
        $statusCounts = (clone $query)
            ->select('status', DB::raw('COUNT(*) as aggregate'))
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        // Whitelisted status filter; unknown values mean "all".
        $status = $request->input('status');
        if (! in_array($status, FormSubmission::STATUSES, true)) {
            $status = null;
        }
        if ($status !== null) {
            $query->where('status', $status);
        }

        // Whitelisted sort; unknown values fall back to the original
        // newest-first default, so parameter-less links behave as before.
        $sort = $request->input('sort');
        if (! in_array($sort, ['newest', 'oldest', 'status', 'status_desc'], true)) {
            $sort = 'newest';
        }
        match ($sort) {
            'oldest'      => $query->orderBy('submitted_at'),
            'status'      => $query->orderByRaw(FormSubmission::statusOrderSql())->orderByDesc('submitted_at'),
            'status_desc' => $query->orderByRaw(FormSubmission::statusOrderSql().' DESC')->orderByDesc('submitted_at'),
            default       => $query->orderByDesc('submitted_at'),
        };

        $submissions = $query->paginate(30)->withQueryString();

        $forms = FormDefinition::withTrashed()
            ->where(fn ($q) => $q->whereNull('deleted_at')->orWhereHas('submissions')->orWhere('form_id', $formId))
            ->withCount(['submissions as pending_submissions_count' => fn ($q) => $q->where('status', 'pending')])
            ->get();

        $historicalForms = FormSubmission::whereDoesntHave('formDefinition')
            ->select('form_id')
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS pending_submissions_count', ['pending'])
            ->groupBy('form_id')
            ->get()
            ->map(function (FormSubmission $row) {
                $historicalForm = new FormDefinition(['form_id' => $row->form_id, 'title_en' => $row->form_id]);
                $historicalForm->pending_submissions_count = (int) $row->pending_submissions_count;

                return $historicalForm;
            });
        $forms = $forms->toBase()->concat($historicalForms)->sortBy('title_en');

        return view('admin.submissions.index', compact('submissions', 'formId', 'forms', 'statusCounts', 'status', 'sort'));
    }

    public function show(FormSubmission $submission)
    {
        $submission->load(['answers', 'uploads', 'formDefinition']);
        $sections = FormSection::with('allFields')
            ->where('form_id', $submission->form_id)
            ->orderBy('order_index')
            ->get();

        return view('admin.submissions.show', compact('submission', 'sections'));
    }

    public function update(Request $request, FormSubmission $submission)
    {
        $data = $request->validate([
            'status'      => ['sometimes', 'in:'.implode(',', FormSubmission::STATUSES)],
            'admin_notes' => ['nullable', 'string', 'max:5000'],
        ]);

        $submission->update($data);

        return redirect()->route('admin.submissions.show', $submission)
            ->with('status', 'Submission updated.');
    }

    public function destroy(FormSubmission $submission)
    {
        $submission->delete();

        $formId = $submission->form_id;
        $filters = $formId !== self::APPLICATION_FORM_ID
            && ($submission->formDefinition()->exists() || FormSubmission::where('form_id', $formId)->exists())
            ? ['form_id' => $formId]
            : [];

        return redirect()->route('admin.submissions.index', $filters)
            ->with('status', 'Submission deleted.');
    }

    public function pdf(FormSubmission $submission)
    {
        $submission->load(['answers', 'uploads', 'formDefinition']);
        $sections = FormSection::with('allFields')
            ->where('form_id', $submission->form_id)
            ->orderBy('order_index')
            ->get();

        $html = view('admin.submissions.pdf', compact('submission', 'sections'))->render();

        $mpdf = new Mpdf([
            'mode'          => 'utf-8',
            'format'        => 'A4',
            'margin_left'   => 15,
            'margin_right'  => 15,
            'margin_top'    => 20,
            'margin_bottom' => 20,
        ]);
        $mpdf->WriteHTML($html);

        $filename = $this->pdfFilename($submission, $sections);

        return response($mpdf->Output($filename, 'S'))
            ->header('Content-Type', 'application/pdf')
            ->header('Content-Disposition', "attachment; filename=\"{$filename}\"");
    }

    private function pdfFilename(FormSubmission $submission, $sections): string
    {
        $englishNameField = $sections
            ->flatMap(fn ($s) => $s->allFields)
            ->first(fn ($f) => $f->field_type === 'text'
                && str_contains(strtolower($f->label_en ?? ''), 'english'));

        if ($englishNameField) {
            $raw = $submission->answerFor($englishNameField->id, 0);
            if ($raw && trim($raw) !== '') {
                $slug = preg_replace('/[^a-zA-Z0-9\s\-]/', '', trim($raw));
                $slug = preg_replace('/\s+/', '-', $slug);
                $slug = preg_replace('/-+/', '-', $slug);
                $slug = trim($slug, '-');
                if ($slug !== '') {
                    return "{$slug}-Application.pdf";
                }
            }
        }

        return "ssbc-submission-{$submission->id}.pdf";
    }

    public function attachment(FormUpload $upload)
    {
        abort_unless($upload->disk()->exists($upload->file_path), 404);

        return $upload->disk()->download($upload->file_path, $upload->file_name);
    }

    private function selectedForm(Request $request): array
    {
        $filters = $request->validate([
            'form_id' => 'nullable|string|max:64',
            'from' => 'nullable|date',
            'to' => 'nullable|date',
        ]);
        $formId = $filters['form_id'] ?? self::APPLICATION_FORM_ID;
        $form = FormDefinition::withTrashed()->where('form_id', $formId)->first();

        if ($form !== null) {
            return [$form->form_id, $form];
        }

        if ($formId !== self::APPLICATION_FORM_ID) {
            // Older submissions may predate their form definition.
            $formId = FormSubmission::where('form_id', $formId)->value('form_id');
            abort_if($formId === null, 404);
        }

        return [$formId, null];
    }

    private function filteredSubmissions(Request $request, string $formId): Builder
    {
        return FormSubmission::where('form_id', $formId)
            ->when($request->filled('from'), fn ($q) => $q->whereDate('submitted_at', '>=', $request->input('from')))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('submitted_at', '<=', $request->input('to')));
    }

    private function exportRows(Request $request, string $formId)
    {
        return $this->filteredSubmissions($request, $formId)
            ->with(['answers', 'uploads'])
            ->when(in_array($request->input('status'), FormSubmission::STATUSES, true),
                fn ($q) => $q->where('status', $request->input('status')))
            ->orderBy('submitted_at')->orderBy('id')->get();
    }

    private function exportName(string $formId, ?FormDefinition $form): string
    {
        $slug = Str::slug($form?->slug ?: $formId) ?: 'form';

        return 'ssbc-'.$slug.'-submissions-'.now()->toDateString();
    }

    public function export(Request $request)
    {
        [$formId, $form] = $this->selectedForm($request);

        return Excel::download(
            new SubmissionsExport($this->exportRows($request, $formId), $formId),
            $this->exportName($formId, $form).'.xlsx'
        );
    }

    public function exportZip(Request $request)
    {
        [$formId, $form] = $this->selectedForm($request);
        $rows = $this->exportRows($request, $formId);
        $name = $this->exportName($formId, $form);
        $path = tempnam(sys_get_temp_dir(), 'ssbc-');
        abort_if($path === false, 500);

        try {
            $zip = new \ZipArchive();
            abort_unless($zip->open($path, \ZipArchive::OVERWRITE) === true, 500);
            $workbook = Excel::raw(new SubmissionsExport($rows, $formId), 'Xlsx');
            abort_unless($zip->addFromString("$name.xlsx", $workbook), 500);
            unset($workbook);

            $missing = [];
            foreach ($rows as $row) {
                $folder = $row->id.' - '.$this->archiveName($row->display_name, 'Applicant');
                foreach ($row->uploads as $upload) {
                    $entry = $folder.'/'.$upload->id.' - '.$this->archiveName($upload->file_name, 'Attachment');
                    $source = $upload->disk()->path($upload->file_path);
                    if (! is_file($source) || ! is_readable($source)) {
                        $missing[] = $entry;
                        continue;
                    }
                    abort_unless($zip->addFile($source, $entry), 500);
                }
            }
            if ($missing) {
                abort_unless($zip->addFromString('Missing attachments.txt', implode("\n", $missing)), 500);
            }
            abort_unless($zip->close(), 500);

            return response()->download($path, "$name.zip")->deleteFileAfterSend();
        } catch (\Throwable $e) {
            unset($zip);
            @unlink($path);
            throw $e;
        }
    }

    private function archiveName(?string $name, string $fallback): string
    {
        $clean = preg_replace('/[^\pL\pM\pN ._()-]+/u', '_', $name ?? '');

        return trim(mb_strcut($clean, 0, 180), ' .') ?: $fallback;
    }
}
