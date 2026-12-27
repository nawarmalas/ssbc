<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\FormDefinition;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class FormDefinitionController extends Controller
{
    public function index()
    {
        $forms = FormDefinition::withCount('submissions')
            ->orderByRaw("visibility = 'public' desc")
            ->orderBy('title_en')
            ->get();

        return view('admin.forms.index', compact('forms'));
    }

    public function store(Request $request)
    {
        $data = $this->details($request);

        $slug = FormDefinition::uniqueSlug($data['title_en']);

        try {
            $form = FormDefinition::create([
                ...$data,
                'slug' => $slug,
                'form_id' => 'private-'.$slug,
                'visibility' => FormDefinition::VISIBILITY_PRIVATE,
                'access_token' => Str::random(48),
                'is_active' => true,
            ]);
        } catch (UniqueConstraintViolationException $e) {
            if (! FormDefinition::withTrashed()->where('slug', $slug)->exists()) {
                throw $e;
            }
            throw ValidationException::withMessages(['title_en' => 'This form name already exists.']);
        }

        return redirect()->route('admin.forms.builder', $form)
            ->with('status', 'Private form created. Add sections and fields, then share the private link.');
    }

    public function update(Request $request, FormDefinition $formDefinition)
    {
        abort_unless($formDefinition->isPrivate(), 403);

        if ($request->has('is_active') && ! $request->has('title_en')) {
            $formDefinition->update($request->validate(['is_active' => ['required', 'boolean']]));

            return redirect()->route('admin.forms.index')->with('status', 'Private form updated.');
        }

        $formDefinition->update($this->details($request, $formDefinition));

        return redirect()->route('admin.forms.builder', $formDefinition)->with('status', 'Form details saved.');
    }

    private function details(Request $request, ?FormDefinition $current = null): array
    {
        foreach (['title_en', 'title_ar', 'description_en', 'description_ar'] as $key) {
            if (is_string($request->input($key))) {
                $request->merge([$key => trim(strip_tags($request->input($key)))]);
            }
        }

        $rules = [
            'description_en' => ['nullable', 'string', 'max:2000'],
            'description_ar' => ['nullable', 'string', 'max:2000'],
        ];
        foreach (['title_en', 'title_ar'] as $column) {
            $rules[$column] = ['bail', 'required', 'string', 'max:255',
                function ($attribute, $value, $fail) use ($current, $column) {
                    if ($current && $value === $current->$column) {
                        return;
                    }
                    if (FormDefinition::when($current, fn ($q) => $q->whereKeyNot($current->id))
                        ->whereRaw("LOWER(TRIM($column)) = ?", [mb_strtolower($value)])->exists()) {
                        $fail('This form name already exists.');
                    }
                },
            ];
        }

        return $request->validate($rules);
    }

    public function destroy(FormDefinition $formDefinition)
    {
        abort_unless($formDefinition->isPrivate(), 403);
        $formDefinition->delete();

        return redirect()->route('admin.forms.index')->with('status', 'Form deleted. Existing submissions are still available.');
    }

    public function joinUs()
    {
        $form = FormDefinition::where('form_id', 'join-us')->firstOrFail();

        return redirect()->route('admin.forms.builder', $form);
    }
}
