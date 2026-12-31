<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ContactSubmission;
use App\Models\NewsPost;
use App\Services\FormSubmissionSummary;

class DashboardController extends Controller
{
    public function index(FormSubmissionSummary $summary)
    {
        $stats = [
            'published_posts' => NewsPost::where('status', 'published')->count(),
            'new_contact' => ContactSubmission::where('status', 'new')->count(),
        ];

        $forms = $summary->forms()->load([
            'submissions' => fn ($query) => $query->latest('submitted_at')->orderByDesc('id')->limit(5),
        ]);
        $contacts = ContactSubmission::latest()->orderByDesc('id')->limit(5)->get();

        return view('admin.dashboard', compact('stats', 'forms', 'contacts'));
    }
}
