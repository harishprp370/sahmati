<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Sahmati\Laravel\Facades\Sahmati;

/**
 * The app's own pages. Everything privacy-related beyond sign-up comes from
 * Sahmati's ready-made screens (Route::sahmati()).
 */
class DemoController extends Controller
{
    public function home()
    {
        return view('home', ['users' => User::query()->latest()->take(5)->get()]);
    }

    public function signup(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:100',
            'email' => 'required|email|unique:users,email',
            'phone' => 'nullable|string|max:20',
            'is_child' => 'nullable|boolean',
        ]);

        $user = User::query()->create($data + ['password' => Str::random(32)]);
        Auth::login($user);
        Sahmati::log($user, 'create', 'account', $user->personalDataResource(), ['name', 'email', 'phone']);
        Sahmati::principals()->touch($user);

        if ($request->boolean('is_child')) {
            Sahmati::principals()->markChild($user);

            return redirect('/privacy')->with('sahmati.status', 'Child account created. A verified parent must give any consent (s.9).');
        }

        // One line records every choice from <x-sahmati::consent-form>.
        Sahmati::ui()->recordChoices($user, Sahmati::ui()->consentPurposes(), $request->input('sahmati_consents', []), $request, 'signup');

        return redirect('/privacy')->with('sahmati.status', 'Welcome! Your choices were recorded with the notice you saw.');
    }

    public function switchUser(User $user)
    {
        Auth::login($user);
        Sahmati::principals()->touch($user);

        return redirect('/privacy');
    }

    public function newsletter()
    {
        return view('newsletter');
    }
}
