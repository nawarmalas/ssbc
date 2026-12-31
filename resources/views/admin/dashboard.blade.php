@extends('layouts.admin')

@section('title', __('admin.dashboard') . ' — ' . __('admin.title'))
@section('page_title', __('admin.overview'))

@section('content')
    <div class="grid grid-cols-2 gap-4 mb-6">
        <a href="{{ route('admin.news.index') }}" class="ssbc-admin-stat-card">
            <p class="ssbc-admin-stat-label">{{ __('admin.published_posts') }}</p>
            <p class="ssbc-admin-stat-value">{{ $stats['published_posts'] }}</p>
        </a>
        <a href="{{ route('admin.contact.index') }}" class="ssbc-admin-stat-card">
            <p class="ssbc-admin-stat-label">{{ __('admin.new_contact') }}</p>
            <p class="ssbc-admin-stat-value">{{ $stats['new_contact'] }}</p>
        </a>
    </div>

    <h2 class="ssbc-admin-stat-label mb-4">{{ __('admin.form_submissions') }}</h2>
    <div class="grid md:grid-cols-2 gap-4 mb-6">
        @foreach($forms as $form)
            @php($scope = ['form_id' => $form->form_id])
            <section id="form-{{ $form->form_id }}" class="ssbc-admin-card min-w-0">
                <div class="px-5 py-4">
                    <h3 class="font-display text-xl font-bold text-ssbc-green break-words">
                        {{ $form->title(app()->getLocale()) }}
                        @if($form->trashed()) <span class="text-sm text-ssbc-sage">{{ __('admin.deleted_form') }}</span> @endif
                    </h3>
                    <div class="flex flex-wrap items-center gap-4 mt-3 text-sm font-semibold">
                        <a class="ssbc-admin-btn-primary" href="{{ route('admin.submissions.index', $scope + ['status' => 'pending']) }}">
                            {{ __('admin.status_pending') }} ({{ $form->pending_submissions_count }})
                        </a>
                        <a class="text-ssbc-green hover:underline" href="{{ route('admin.submissions.index', $scope) }}">
                            {{ __('admin.view_all') }} ({{ $form->submissions_count }})
                        </a>
                        <a class="text-ssbc-green hover:underline" href="{{ route('admin.submissions.export', $scope) }}">
                            {{ __('admin.export_excel') }}
                        </a>
                    </div>
                </div>
                @include('admin.dashboard-recent', ['rows' => $form->submissions, 'showRoute' => 'admin.submissions.show'])
            </section>
        @endforeach
    </div>

    <section id="contacts" class="ssbc-admin-card">
        <div class="flex items-center justify-between px-5 py-4">
            <h2 class="font-display text-xl font-bold text-ssbc-green">{{ __('admin.recent_contacts') }}</h2>
            <a class="text-sm font-semibold text-ssbc-green hover:underline" href="{{ route('admin.contact.index') }}">{{ __('admin.view_all') }}</a>
        </div>
        @include('admin.dashboard-recent', ['rows' => $contacts, 'showRoute' => 'admin.contact.show'])
    </section>
@endsection
