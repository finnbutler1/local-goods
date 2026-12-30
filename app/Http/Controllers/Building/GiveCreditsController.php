<?php

namespace App\Http\Controllers\Building;

use App\Enums\Occasion;
use App\Http\Controllers\Controller;
use App\Models\CreditAllocation;
use App\Models\Employer;
use App\Services\Buildings\BuildingGifts;
use App\Services\Forms\FormAttempt;
use App\Services\Forms\FormSubmissions;
use App\Support\CurrentOrganization;
use App\Support\PurchaseStory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A building manager gives credits (ADR 0062): an occasion and people, then
 * the list to look at, then one approval. Looking saves nothing.
 */
class GiveCreditsController extends Controller
{
    public function __construct(private BuildingGifts $gifts) {}

    public function show(Request $request): View
    {
        $building = $this->building();
        $asked = Occasion::tryFrom((string) $request->query('for'));

        return view('building.give', [
            'building' => $building,
            'occasions' => $building->activeOccasions(),
            'asked' => in_array($asked, $building->activeOccasions(), true) ? $asked : null,
            // People who moved out can't be given credits: Residents lists them.
            // The newest first: a move-in gift is usually for one of them.
            'residents' => $building->employees()->whereNull('left_at')->orderByDesc('id')->get(),
            'receiving' => $building->employees()->receivingCredits()->pluck('id')->flip(),
            'givingPaused' => PurchaseStory::paused($building),
        ]);
    }

    /** The list, before anything happens. Saves nothing. */
    public function preview(Request $request): View|RedirectResponse
    {
        Gate::authorize('manage-employer-program');
        $building = $this->building();
        $data = $request->validate(['occasion' => $this->occasion($building), 'who' => ['required', Rule::in(['all', 'some'])],
            'resident_ids' => ['required_if:who,some', 'array', 'max:5000'], 'resident_ids.*' => ['integer']], $this->messages());

        try {
            $list = $this->gifts->preview($building, Occasion::from($data['occasion']), $data['who'] === 'all' ? null : self::ids($data['resident_ids']));
        } catch (InvalidArgumentException $e) {
            return redirect()->route('building.give')->withInput()->withErrors(['resident_ids' => $e->getMessage()]);
        }

        return view('building.give-preview', ['building' => $building, 'list' => $list, 'givingPaused' => PurchaseStory::paused($building)]);
    }

    public function store(Request $request, FormSubmissions $forms): Response
    {
        Gate::authorize('manage-employer-program');
        $building = $this->building();
        $data = $request->validate(['occasion' => $this->occasion($building), 'resident_ids' => ['required', 'array', 'max:5000'], 'resident_ids.*' => ['integer'],
            'seen' => ['required', 'string', 'size:64'], 'again' => ['nullable', 'boolean']], $this->messages());
        [$ids, $again] = [self::ids($data['resident_ids']), (bool) ($data['again'] ?? false)];

        return $forms->once($request, FormSubmissions::BUILDING_GIFT, ['employer' => $building->id, 'occasion' => $data['occasion'], 'to' => $ids, 'seen' => $data['seen'], 'again' => $again],
            function (FormAttempt $attempt) use ($building, $data, $ids, $again, $request) {
                try {
                    $this->gifts->approve($building, Occasion::from($data['occasion']), $ids, $data['seen'], $again, $request->user(),
                        fn (array $gifts) => $attempt->finish(['allocation_ids' => array_map(fn (CreditAllocation $gift) => $gift->id, $gifts)]));
                } catch (InvalidArgumentException $e) {
                    return redirect()->route('building.give', ['for' => $data['occasion']])->with('error', $e->getMessage());
                }

                return null;
            });
    }

    /** @return list<int> */
    private static function ids(array $ids): array
    {
        return collect($ids)->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
    }

    /** @return list<mixed> */
    private function occasion(Employer $building): array
    {
        return ['required', Rule::enum(Occasion::class)->only($building->organizationKind()->occasions())];
    }

    /** @return array<string, string> */
    private function messages(): array
    {
        return ['occasion' => 'Choose what the credits are for.', 'who' => 'Choose who gets the credits.', 'resident_ids.required_if' => BuildingGifts::NOBODY, 'resident_ids.*' => BuildingGifts::NOBODY];
    }

    private function building(): Employer
    {
        return app(CurrentOrganization::class)->employer() ?? abort(404);
    }
}
