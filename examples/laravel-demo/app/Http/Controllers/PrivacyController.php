<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Sahmati\Laravel\Exceptions\SahmatiException;
use Sahmati\Laravel\Facades\Sahmati;
use Sahmati\Laravel\Models\DataRequest;

/**
 * Demo flows for sahmati/laravel. Kept in one controller so it's easy to read.
 */
class PrivacyController extends Controller
{
    private const CONSENT_PURPOSES = ['marketing', 'analytics'];

    /** Sign-up with the notice shown before consent (s.5, Rule 3). */
    public function home()
    {
        $notice = Sahmati::notices()->current('marketing');

        return view('home', [
            'notice' => $notice,
            'purposes' => collect(self::CONSENT_PURPOSES)->mapWithKeys(fn ($k) => [$k => Sahmati::purposes()->get($k)]),
            'users' => User::query()->latest()->take(5)->get(),
        ]);
    }

    public function signup(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:100',
            'email' => 'required|email|unique:users,email',
            'phone' => 'nullable|string|max:20',
            'is_child' => 'nullable|boolean',
            'consents' => 'array',
        ]);

        $user = User::query()->create($data + ['password' => Str::random(32)]);
        Auth::login($user);
        Sahmati::log($user, 'create', 'account', $user->personalDataResource(), ['name', 'email', 'phone']);
        Sahmati::principals()->touch($user);

        if ($request->boolean('is_child')) {
            Sahmati::principals()->markChild($user);

            return redirect('/privacy')->with('status', 'Account created as a child. A parent must verify before any consent (s.9).');
        }

        foreach (self::CONSENT_PURPOSES as $purpose) {
            in_array($purpose, $data['consents'] ?? [], true)
                ? $user->consent($purpose)->grant('web', ['ip' => $request->ip(), 'user_agent' => $request->userAgent()])
                : $user->consent($purpose)->deny('web');
        }

        return redirect('/privacy')->with('status', 'Welcome! Your choices were recorded with the notice you saw.');
    }

    public function switchUser(User $user)
    {
        Auth::login($user);
        Sahmati::principals()->touch($user);

        return redirect('/privacy');
    }

    /** The person's privacy page: consents, history, requests (Rule 14(1)). */
    public function privacy()
    {
        $user = Auth::user();

        return view('privacy', [
            'user' => $user,
            'isChild' => Sahmati::principals()->isChild($user),
            'consents' => collect(self::CONSENT_PURPOSES)->mapWithKeys(fn ($p) => [$p => [
                'purpose' => Sahmati::purposes()->get($p),
                'state' => $user->consent($p)->state(),
                'allowed' => $user->hasConsent($p),
            ]]),
            'history' => $user->consentHistory(),
            'requests' => DataRequest::query()->where('principal_id', (string) $user->id)->latest()->get(),
        ]);
    }

    public function updateConsent(Request $request, string $purpose)
    {
        abort_unless(in_array($purpose, self::CONSENT_PURPOSES, true), 404);
        $user = Auth::user();

        try {
            $request->input('action') === 'grant'
                ? $user->consent($purpose)->grant('web', ['ip' => $request->ip(), 'user_agent' => $request->userAgent()])
                : $user->consent($purpose)->withdraw();
        } catch (SahmatiException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', 'Saved.');
    }

    public function openRequest(Request $request)
    {
        $data = $request->validate([
            'type' => 'required|in:access,erasure,grievance,correction',
            'message' => 'nullable|string|max:1000',
        ]);

        $req = Sahmati::requests()->open(Auth::user(), $data['type'], 'session', array_filter(['message' => $data['message'] ?? null]));

        // Access requests can be answered at once in this demo.
        if ($req->type === 'access') {
            Sahmati::requests()->complete($req);
        }

        return back()->with('status', ucfirst($req->type).' request received. Due by '.$req->due_at->toFormattedDayDateString().'.');
    }

    public function download(DataRequest $dataRequest)
    {
        abort_unless($dataRequest->principal_id === (string) Auth::id() && $dataRequest->type === 'access', 403);

        return response()->json($dataRequest->response, 200, [
            'Content-Disposition' => 'attachment; filename="my-data.json"',
        ], JSON_PRETTY_PRINT);
    }

    /** Guarded by ->middleware('sahmati.consent:marketing'). */
    public function newsletter()
    {
        return view('newsletter');
    }

    /** Minimal staff page: complete or reject requests, record a breach. */
    public function admin()
    {
        return view('admin', [
            'requests' => DataRequest::query()->latest()->get(),
            'breaches' => \Sahmati\Laravel\Models\Breach::query()->latest()->get(),
        ]);
    }

    public function completeRequest(DataRequest $dataRequest)
    {
        Sahmati::requests()->complete($dataRequest, ['message' => 'Done by the privacy desk.']);

        return back()->with('status', 'Request completed.');
    }

    public function rejectRequest(DataRequest $dataRequest)
    {
        Sahmati::requests()->reject($dataRequest, 'frivolous', 'Demo rejection.');

        return back()->with('status', 'Request rejected with a reason.');
    }

    public function recordBreach(Request $request)
    {
        $data = $request->validate(['description' => 'required|string', 'kind' => 'required|in:confidentiality,integrity,availability']);
        Sahmati::breaches()->record($data);

        return back()->with('status', 'Breach recorded. Board report due in 72 hours.');
    }
}
