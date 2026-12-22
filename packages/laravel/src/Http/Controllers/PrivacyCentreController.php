<?php

namespace Sahmati\Laravel\Http\Controllers;

use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Str;
use Sahmati\Laravel\Exceptions\SahmatiException;
use Sahmati\Laravel\Notices\NoticeManager;
use Sahmati\Laravel\Requests\RequestManager;
use Sahmati\Laravel\Support\PrincipalRef;
use Sahmati\Laravel\Ui\PrivacyCentre;

/** The person's own privacy page (Route::sahmati()). */
class PrivacyCentreController extends Controller
{
    public function __construct(private PrivacyCentre $centre) {}

    public function index(Request $request): View
    {
        $user = $request->user();

        return view('sahmati::privacy.index', [
            'overview' => $this->centre->overview($user),
            'history' => $this->centre->history($user),
        ]);
    }

    public function consent(Request $request, string $purpose): RedirectResponse
    {
        $data = $request->validate(['action' => 'required|in:grant,withdraw']);

        try {
            $this->centre->setConsent($request->user(), $purpose, $data['action'], $request);
        } catch (SahmatiException $e) {
            return back()->with('sahmati.error', $e->getMessage());
        }

        return back()->with('sahmati.status', $data['action'] === 'grant' ? 'Consent given.' : 'Consent withdrawn.');
    }

    public function storeRequest(Request $request, RequestManager $requests): RedirectResponse
    {
        $data = $request->validate([
            'type' => 'required|string',
            'message' => 'nullable|string|max:2000',
            'nominee_name' => 'required_if:type,nomination|nullable|string|max:200',
            'nominee_contact' => 'required_if:type,nomination|nullable|string|max:200',
        ]);

        $details = array_filter([
            'message' => $data['message'] ?? null,
            'name' => $data['nominee_name'] ?? null,
            'contact' => $data['nominee_contact'] ?? null,
        ]);
        $req = $this->centre->openRequest($request->user(), $data['type'], $details);

        if ($req->type === 'access' && config('sahmati.ui.instant_access', true)) {
            $requests->complete($req);
        }

        return back()->with('sahmati.status', Str::ucfirst($req->type).' request received. We will respond by '.$req->due_at->toFormattedDayDateString().'.');
    }

    public function download(Request $request, string $id): JsonResponse
    {
        $req = $this->centre->ownRequest($request->user(), $id);
        abort_unless($req->type === 'access' && is_array($req->response['export'] ?? null), 404);

        return response()->json($req->response, 200, [
            'Content-Disposition' => 'attachment; filename="my-data-'.$req->created_at->format('Y-m-d').'.json"',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    }

    /** Public: the current notice (Rule 3). */
    public function notice(NoticeManager $notices): View
    {
        $keys = array_keys(config('sahmati.purposes', []));
        $notice = collect($keys)->map(fn ($k) => $notices->current($k))->filter()->sortByDesc('published_at')->first();

        return view('sahmati::privacy.notice', ['notice' => $notice]);
    }

    /** Cookie/tracking banner choice, for guests and signed-in people. */
    public function banner(Request $request): RedirectResponse
    {
        $data = $request->validate(['choice' => 'required|in:accept,reject,custom', 'purposes' => 'array']);
        $offered = $this->centre->bannerPurposes();
        $chosen = match ($data['choice']) {
            'accept' => $offered,
            'reject' => [],
            'custom' => array_values(array_intersect($data['purposes'] ?? [], $offered)),
            default => [],   // unreachable: 'choice' is validated above
        };

        $principal = $request->user() ?? self::visitor($request);
        try {
            $this->centre->recordChoices($principal, $offered, $chosen, $request, 'banner');
        } catch (SahmatiException $e) {
            return back()->with('sahmati.error', $e->getMessage());
        }

        return back()->withCookie(cookie()->forever('sahmati_banner', '1'));
    }

    /** A stable anonymous id for a visitor who isn't signed in. */
    public static function visitor(Request $request): PrincipalRef
    {
        $id = $request->cookie('sahmati_visitor');
        if (! is_string($id) || ! Str::isUlid($id)) {
            $id = (string) Str::ulid();
            cookie()->queue(cookie()->forever('sahmati_visitor', $id));
        }

        return new PrincipalRef('visitor', $id);
    }
}
