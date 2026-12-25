<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ChangelogEntry;
use App\Services\Forms\FormAttempt;
use App\Services\Forms\FormSubmissions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/** Platform admin only: write notes that reviewers see under "What's new". */
class ChangelogController extends Controller
{
    public function index(): View
    {
        Gate::authorize('manage-changelog');

        return view('admin.changelog', ['entries' => ChangelogEntry::latest('published_at')->latest('id')->get()]);
    }

    public function store(Request $request, FormSubmissions $forms): Response
    {
        Gate::authorize('manage-changelog');

        $data = $request->validate([
            'title' => ['required', 'string', 'max:150'],
            'body' => ['required', 'string', 'max:5000'],
        ]);

        return $forms->once($request, FormSubmissions::CHANGELOG, $data, function (FormAttempt $attempt) use ($data) {
            DB::transaction(fn () => $attempt->finish(['id' => ChangelogEntry::create([...$data, 'published_at' => now()])->id]));

            return null;
        });
    }
}
