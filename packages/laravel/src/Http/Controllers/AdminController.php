<?php

namespace Sahmati\Laravel\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Sahmati\Laravel\Breaches\BreachManager;
use Sahmati\Laravel\Exceptions\SahmatiException;
use Sahmati\Laravel\Holds\HoldManager;
use Sahmati\Laravel\Models\Breach;
use Sahmati\Laravel\Models\DataRequest;
use Sahmati\Laravel\Models\ProcessorNotification;
use Sahmati\Laravel\Processors\ProcessorNotifier;
use Sahmati\Laravel\Requests\RequestManager;
use Sahmati\Laravel\Support\PrincipalRef;

/** Staff console (Route::sahmati()). Routes are behind the 'can:<admin_gate>' middleware. */
class AdminController extends Controller
{
    public function index(Request $request): View
    {
        $status = $request->query('status', 'open');
        $requests = DataRequest::query()
            ->when($status === 'open', fn ($q) => $q->whereNotIn('status', ['completed', 'rejected']))
            ->when($status === 'closed', fn ($q) => $q->whereIn('status', ['completed', 'rejected']))
            ->orderBy('due_at')
            ->paginate(25)->withQueryString();

        return view('sahmati::admin.index', [
            'requests' => $requests,
            'status' => $status,
            'overdue' => DataRequest::query()->whereNotIn('status', ['completed', 'rejected'])->where('due_at', '<', now())->count(),
            'openBreaches' => Breach::query()->where('status', 'open')->count(),
        ]);
    }

    public function showRequest(string $id, HoldManager $holds): View
    {
        $req = DataRequest::query()->findOrFail($id);
        $ref = new PrincipalRef($req->principal_type, $req->principal_id);

        return view('sahmati::admin.request', [
            'request' => $req,
            'holds' => $holds->active($ref),
            'history' => DataRequest::query()->where($ref->columns())->latest()->get(),
            'reasons' => DataRequest::REJECT_REASONS,
        ]);
    }

    public function completeRequest(Request $request, string $id, RequestManager $requests): RedirectResponse
    {
        $data = $request->validate(['message' => 'nullable|string|max:2000']);
        try {
            $done = $requests->complete($id, array_filter(['message' => $data['message'] ?? null]), $this->staff($request));
        } catch (SahmatiException|\InvalidArgumentException $e) {
            return back()->with('sahmati.error', $e->getMessage());
        } catch (\Throwable $e) {
            // An erasure source failed: the request stays in progress and shows which one.
            report($e);

            return back()->with('sahmati.error', 'Erasure is not finished: '.$e->getMessage().' Press Complete again to retry the failed part.');
        }

        return back()->with('sahmati.status', $done->status === 'completed'
            ? 'Request completed.'
            : 'Erasure started. It finishes in the background; this page shows its progress.');
    }

    public function rejectRequest(Request $request, string $id, RequestManager $requests): RedirectResponse
    {
        $data = $request->validate(['reason' => 'required|in:'.implode(',', DataRequest::REJECT_REASONS), 'note' => 'nullable|string|max:2000']);
        try {
            $requests->reject($id, $data['reason'], $data['note'] ?? null, $this->staff($request));
        } catch (SahmatiException $e) {
            return back()->with('sahmati.error', $e->getMessage());
        }

        return back()->with('sahmati.status', 'Request rejected. The person sees the reason.');
    }

    public function breaches(): View
    {
        return view('sahmati::admin.breaches', [
            'breaches' => Breach::query()->latest('aware_at')->paginate(25),
            'kinds' => Breach::KINDS,
        ]);
    }

    public function storeBreach(Request $request, BreachManager $breaches): RedirectResponse
    {
        $data = $request->validate([
            'kind' => 'required|in:'.implode(',', Breach::KINDS),
            'description' => 'required|string|max:5000',
            'aware_at' => 'nullable|date',
            'affected_count' => 'nullable|integer|min:0',
        ]);
        $breach = $breaches->record(array_filter($data, fn ($v) => $v !== null));

        return redirect()->route('sahmati.admin.breach', $breach->id)->with('sahmati.status', 'Breach recorded. Board report due '.$breach->report_due_at->toDayDateTimeString().' UTC.');
    }

    public function showBreach(string $id, BreachManager $breaches): View
    {
        $breach = Breach::query()->findOrFail($id);

        return view('sahmati::admin.breach', ['breach' => $breach, 'draft' => $breaches->reportDraft($breach)]);
    }

    public function updateBreach(Request $request, string $id, BreachManager $breaches): RedirectResponse
    {
        $breach = Breach::query()->findOrFail($id);
        $data = $request->validate([
            'action' => 'required|in:initial_notice,extend,report,close',
            'until' => 'required_if:action,extend|nullable|date',
            'cause' => 'nullable|string|max:10000', 'mitigation' => 'nullable|string|max:10000',
            'remediation' => 'nullable|string|max:10000', 'findings' => 'nullable|string|max:10000',
        ]);

        try {
            match ($data['action']) {
                'initial_notice' => $breaches->markInitialNotice($breach),
                'extend' => $breaches->extend($breach, CarbonImmutable::parse($data['until'])),
                'report' => $breaches->markReported($breach, array_filter($data)),
                'close' => $breaches->close($breach),
                default => throw new \InvalidArgumentException('Unknown action.'),
            };
        } catch (\InvalidArgumentException|SahmatiException $e) {
            // e.g. closing a breach twice: say so to staff rather than a 500.
            return back()->with('sahmati.error', $e->getMessage());
        }

        return back()->with('sahmati.status', 'Saved.');
    }

    public function processors(Request $request): View
    {
        $status = $request->query('status');

        return view('sahmati::admin.processors', [
            'notifications' => ProcessorNotification::query()
                ->when($status, fn ($q) => $q->where('status', $status))
                ->latest()->paginate(50)->withQueryString(),
            'failed' => ProcessorNotification::query()->where('status', 'failed')->count(),
            'configured' => app(ProcessorNotifier::class)->configured(),
            'status' => $status,
        ]);
    }

    public function retryProcessors(ProcessorNotifier $notifier): RedirectResponse
    {
        return back()->with('sahmati.status', $notifier->retryFailed().' notification(s) queued again.');
    }

    /** Who is acting in the console, saved as the request's `handled_by`. */
    private function staff(Request $request): ?string
    {
        $user = $request->user();

        return $user === null ? null : $user->getMorphClass().':'.$user->getAuthIdentifier();
    }
}
