<?php

namespace Sahmati\Laravel\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Sahmati\Laravel\Exceptions\SahmatiException;
use Sahmati\Laravel\Notices\NoticeManager;
use Sahmati\Laravel\Requests\RequestManager;
use Sahmati\Laravel\Ui\PrivacyCentre;

/**
 * JSON API for SPAs and mobile apps (Route::sahmatiApi()). Same rules as the screens.
 *
 *   GET    /api/privacy                       overview: consents, requests
 *   POST   /api/privacy/consents/{purpose}    {action: grant|withdraw|deny, notice_id?}
 *   GET    /api/privacy/history               consent records
 *   POST   /api/privacy/requests              {type, message?, nominee_name?, nominee_contact?}
 *   GET    /api/privacy/requests/{id}         one request (with response when closed)
 *   GET    /api/privacy/notice/{purpose}      current notice for a purpose
 *   GET    /api/privacy/banner                banner purposes and choices (guests too)
 *   POST   /api/privacy/banner                {choice: accept|reject|custom, purposes?, notice_ids?}
 *
 * Contract: spec/http.md
 */
class ApiController extends Controller
{
    public function __construct(private PrivacyCentre $centre) {}

    public function overview(Request $request): JsonResponse
    {
        return response()->json($this->centre->overview($request->user()));
    }

    public function consent(Request $request, string $purpose): JsonResponse
    {
        $data = $request->validate(['action' => 'required|in:grant,withdraw,deny', 'notice_id' => 'nullable|string|ulid']);

        try {
            $this->centre->setConsent($request->user(), $purpose, $data['action'], $request, 'api', $data['notice_id'] ?? null);
        } catch (SahmatiException $e) {
            return response()->json(['error' => $e->errorCode, 'message' => $e->getMessage()], 422);
        }

        return response()->json($this->centre->overview($request->user()));
    }

    public function history(Request $request): JsonResponse
    {
        return response()->json($this->centre->history($request->user())
            ->map->only(['id', 'purpose_key', 'action', 'actor', 'source', 'notice_id', 'at'])->values());
    }

    public function storeRequest(Request $request, RequestManager $requests): JsonResponse
    {
        $data = $request->validate([
            'type' => 'required|string',
            'message' => 'nullable|string|max:2000',
            'nominee_name' => 'required_if:type,nomination|nullable|string|max:200',
            'nominee_contact' => 'required_if:type,nomination|nullable|string|max:200',
        ]);
        try {
            $req = $this->centre->openRequest($request->user(), $data['type'], array_filter([
                'message' => $data['message'] ?? null,
                'name' => $data['nominee_name'] ?? null,
                'contact' => $data['nominee_contact'] ?? null,
            ]));
        } catch (SahmatiException $e) {
            return response()->json(['error' => $e->errorCode, 'message' => $e->getMessage()], 422);
        }
        if ($req->type === 'access' && config('sahmati.ui.instant_access', true)) {
            $req = $requests->complete($req);
        }

        return response()->json($this->centre->requestSummary($req), 201);
    }

    public function showRequest(Request $request, string $id): JsonResponse
    {
        $req = $this->centre->ownRequest($request->user(), $id);

        return response()->json($this->centre->requestSummary($req) + ['response' => $req->isClosed() ? $req->response : null]);
    }

    public function notice(string $purpose, NoticeManager $notices): JsonResponse
    {
        $notice = $notices->current($purpose);
        abort_if($notice === null, 404);

        return response()->json($notice->only(['id', 'version', 'locale', 'purpose_keys', 'data_items', 'body', 'published_at']));
    }

    public function banner(Request $request): JsonResponse
    {
        return response()->json($this->centre->bannerState($request->user() ?? PrivacyCentreController::visitor($request)));
    }

    public function storeBanner(Request $request): JsonResponse
    {
        $data = $request->validate([
            'choice' => 'required|in:accept,reject,custom', 'purposes' => 'array', 'purposes.*' => 'string',
            'notice_ids' => 'array', 'notice_ids.*' => 'string|ulid',
        ]);
        $offered = $this->centre->bannerPurposes();
        $chosen = match ($data['choice']) {
            'accept' => $offered,
            'reject' => [],
            'custom' => array_values(array_intersect($offered, $data['purposes'] ?? [])),
            default => [],   // unreachable: 'choice' is validated above
        };
        $principal = $request->user() ?? PrivacyCentreController::visitor($request);

        try {
            $this->centre->recordChoices($principal, $offered, $chosen, $request, 'banner', $data['notice_ids'] ?? []);
        } catch (SahmatiException $e) {
            return response()->json(['error' => $e->errorCode, 'message' => $e->getMessage()], 422);
        }

        return response()->json($this->centre->bannerState($principal));
    }
}
