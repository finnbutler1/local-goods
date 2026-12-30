<?php

namespace App\Http\Controllers\Employer;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\EmployeeGroup;
use App\Models\Employer;
use App\Services\Employers\EmployerTerms;
use App\Services\Forms\FormAttempt;
use App\Services\Forms\FormSubmissions;
use App\Services\Invitations\InvitationRules;
use App\Services\Roster\ListFile;
use App\Services\Roster\ListInvites;
use App\Services\Roster\ListUpload;
use App\Services\Sandbox\Sandbox;
use App\Services\Sandbox\SandboxTemplateBuilder;
use App\Support\CurrentOrganization;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\View\View;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Adding many people from a CSV file (ADR 0061), in three presses: check the
 * file (saves nothing), add the people ticked, and send their invites. The
 * file is read where PHP put it and is never copied, stored or logged.
 */
class ListUploadController extends Controller
{
    public function show(Request $request): View
    {
        return $this->page($request);
    }

    /** A made-up list to try. Its addresses can never reach anyone. */
    public function sample(): Response
    {
        $at = Sandbox::active() ? 'sandbox.invalid' : 'example.com';
        if ($this->employer()->isBuilding()) {
            $rows = "name,email\nAlex Sample,alex.sample@{$at}\nBriar Sample,briar.sample@{$at}\nCasey Sample,\n";

            return response()->streamDownload(fn () => print ($rows), 'resident-list-sample.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
        }
        // In a sandbox the example groups it starts with, if they still have those names.
        $groups = Sandbox::active() ? EmployeeGroup::where('employer_id', $this->employer()->id)->whereNull('archived_at')->whereIn('name', array_keys(SandboxTemplateBuilder::GROUPS))->orderBy('id')->pluck('name')->all() : [];
        [$first, $second] = [$groups[0] ?? '', $groups[1] ?? ''];
        $rows = "name,work email,group\nAlex Sample,alex.sample@{$at},{$first}\nBriar Sample,briar.sample@{$at},{$second}\nCasey Sample,,\n";

        return response()->streamDownload(fn () => print ($rows), 'employee-list-sample.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function check(Request $request, ListUpload $upload): View|RedirectResponse
    {
        $employer = $this->mayManage($request);
        $file = $request->file('file');
        try {
            $read = ListFile::read(self::textOf($file));
        } catch (InvalidArgumentException $e) {
            return redirect()->route('employer.upload')->withErrors(['file' => $e->getMessage()]);
        }
        $checked = $upload->check($employer, $read['rows']);

        return $this->page($request, ['checked' => $checked, 'notRead' => $read['not_read'], 'list' => $upload->seal($employer, $request->user(), $checked)]);
    }

    public function store(Request $request, ListUpload $upload, FormSubmissions $forms): Response
    {
        $employer = $this->mayManage($request);
        $list = $request->input('list');
        $list = is_string($list) ? $list : '';
        $ticked = collect((array) $request->input('rows', []))->filter(fn ($row) => is_string($row) && ctype_digit($row))->map(fn ($row) => (int) $row)->unique()->sort()->values()->all();

        return $forms->once($request, FormSubmissions::UPLOAD, ['employer' => $employer->id, 'list' => hash('sha256', $list), 'rows' => $ticked],
            function (FormAttempt $attempt) use ($upload, $employer, $request, $list, $ticked) {
                try {
                    $upload->add($employer, $request->user(), $list, $ticked,
                        fn (array $added) => $attempt->finish(['id' => $added[0]->id, 'ids' => array_map(fn (Employee $e) => $e->id, $added)]));
                } catch (InvalidArgumentException $e) {
                    return redirect()->route('employer.upload')->with('error', $e->getMessage());
                }

                return null;
            });
    }

    public function invite(Request $request, ListInvites $invites): RedirectResponse
    {
        $employer = $this->mayManage($request);
        $back = redirect()->to(route('employer.upload').'#invites');
        if (! ListInvites::on()) {
            return $back->with('error', 'Email is off here, so no invite was sent. Make invite links on the People page.');
        }
        $done = $invites->sendNext($employer, $request->user());
        if ($done['refused'] !== [] || $done['not_sent'] > 0) {
            $said = $done['sent'].($done['sent'] === 1 ? ' invite was' : ' invites were').' sent.';
            if ($done['not_sent'] > 0) {
                $said .= " {$done['not_sent']} more could not be emailed: press New link on them under Pending invites on People.";
            }

            return $back->with('notice', trim($said.' '.implode(' ', array_slice($done['refused'], 0, 5))));
        }

        return $back->with('status', $done['sent'] === 0 ? 'Nobody is waiting for an invite.' : ($done['sent'] === 1 ? '1 invite was' : $done['sent'].' invites were').' sent.');
    }

    /** @param  array<string, mixed>  $with */
    private function page(Request $request, array $with = []): View
    {
        $employer = $this->employer();
        $rule = InvitationRules::refusal($request->user(), $employer);

        return view('employer.upload', $with + [
            'employer' => $employer,
            'readOnly' => $request->user()->isReadOnly(),
            'refusal' => $rule,
            'termsPending' => EmployerTerms::pending($employer),
            'waiting' => ListInvites::waiting($employer)->count(),
            'emailOn' => ListInvites::on(),
            'checked' => null,
        ]);
    }

    /** @throws InvalidArgumentException */
    private static function textOf(mixed $file): string
    {
        if (! $file instanceof UploadedFile) {
            throw new InvalidArgumentException('Choose a CSV file first.');
        }
        if (in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || ($file->isValid() && $file->getSize() > ListFile::MOST_BYTES)) {
            throw new InvalidArgumentException(ListFile::TOO_BIG);
        }
        if (! $file->isValid()) {
            throw new InvalidArgumentException('The file didn\'t arrive in one piece. Try again.');
        }

        return (string) file_get_contents($file->getRealPath());
    }

    private function mayManage(Request $request): Employer
    {
        $employer = $this->employer();
        if ($reason = InvitationRules::refusal($request->user(), $employer)) {
            abort(403, $reason);
        }

        return $employer;
    }

    private function employer(): Employer
    {
        return app(CurrentOrganization::class)->employer() ?? abort(404);
    }
}
