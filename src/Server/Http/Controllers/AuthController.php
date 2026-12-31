<?php

namespace Kaveh\Server\Http\Controllers;

use Kaveh\Server\Models\Organization;
use Kaveh\Server\Models\Project;
use Kaveh\Server\Support\ProjectOnboarding;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\View\View;

class AuthController extends Controller
{
    public function showLogin(): View
    {
        return view('kaveh::auth.login');
    }

    public function showRegister(): View
    {
        abort_unless(self::registrationOpen(), 404);

        return view('kaveh::auth.register');
    }

    /**
     * Open registration is a takeover path on a public dashboard. Allow it only
     * for first-user bootstrap, or when the host opts in with
     * KAVEH_ALLOW_REGISTRATION=true.
     */
    public static function registrationOpen(): bool
    {
        if ((bool) config('kaveh.server.allow_registration', false)) {
            return true;
        }

        $userModel = config('kaveh.server.user_model', \App\Models\User::class);
        if (! is_string($userModel) || ! class_exists($userModel)) {
            return false;
        }

        try {
            return $userModel::query()->count() === 0;
        } catch (\Throwable) {
            return false;
        }
    }

    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required'],
        ]);

        if (! Auth::attempt($credentials, $request->boolean('remember'))) {
            return back()->withErrors(['email' => 'Invalid credentials'])->onlyInput('email');
        }

        $request->session()->regenerate();

        ProjectController::maybeFlashFirstLoginOnboarding();

        return redirect()->intended(route('kaveh.dashboard'));
    }

    public function register(Request $request): RedirectResponse
    {
        abort_unless(self::registrationOpen(), 404);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'unique:users,email'],
            'password' => ['required', 'confirmed', 'min:8'],
            'organization' => ['required', 'string', 'max:120'],
        ]);

        $userModel = config('kaveh.server.user_model', \App\Models\User::class);

        $user = $userModel::query()->create([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => Hash::make($data['password']),
        ]);

        $org = Organization::query()->create([
            'name' => $data['organization'],
            'slug' => Str::slug($data['organization']).'-'.Str::lower(Str::random(4)),
        ]);
        $org->users()->attach($user->id, ['role' => 'owner']);

        $project = Project::query()->create([
            'organization_id' => $org->id,
            'name' => 'Default',
            'slug' => 'default',
        ]);

        Auth::login($user);
        ProjectOnboarding::flash($project, 'default');
        ProjectOnboarding::markSeen((int) $user->id);

        return redirect()->route('kaveh.dashboard');
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('kaveh.login');
    }
}
