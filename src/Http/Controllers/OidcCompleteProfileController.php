<?php
namespace FlorianBerger\Oidc\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Mail\NewUserMail;
use App\Mail\WelcomeMail;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;
use FlorianBerger\Oidc\Mail\WelcomeActiveMail;
use FlorianBerger\Oidc\Models\OidcIdentity;
use FlorianBerger\Oidc\Models\OidcProvider;
use FlorianBerger\Oidc\Services\DebugLog;
use FlorianBerger\Oidc\Services\Registration;

/**
 * Finishes a new OIDC signup: the callback keeps the verified claims in the session, here only the fields are
 * collected which xTIPP still requires (like the registration of xTIPP) before the account is created.
 */
class OidcCompleteProfileController extends Controller {
    /**
     * Show the "complete your profile" form
     *
     * @param Request $request
     *
     * @return View|RedirectResponse
     */
    public function show(Request $request): View|RedirectResponse {
        $pending = $request->session()->get('plugin-oidc.pending');

        if (!$pending) {
            return redirect()->route('login');
        }

        if (!Registration::allowed()) {
            return $this->registrationDisabled($request);
        }

        return view('oidc::complete-profile', [
            'pending' => $pending,
        ]);
    }

    /**
     * Create the account from the pending claims and the submitted fields
     *
     * @param Request $request
     *
     * @return RedirectResponse
     */
    public function store(Request $request): RedirectResponse {
        $pending = $request->session()->get('plugin-oidc.pending');

        if (!$pending) {
            return redirect()->route('login');
        }

        if (!Registration::allowed()) {
            return $this->registrationDisabled($request);
        }

        $oidcProvider = OidcProvider::active()->find($pending['provider_id']);

        if (!$oidcProvider) {
            DebugLog::log('registration refused: the provider was deactivated or deleted in the meantime.', null, ['provider_id' => $pending['provider_id']]);

            $request->session()->forget('plugin-oidc.pending');

            return redirect()->route('login')->with('message-danger', trans('oidc::ui.message.invalid_flow'));
        }

        $email = $pending['email'];

        $rules = [];

        if (!$email) {
            $rules['email'] = 'required|email|max:255|unique:users,email';
        }

        if (config('xtipp.user-nickname') === 1) {
            $rules['nickname'] = 'required|max:255|unique:users,nickname';
        }

        if (config('xtipp.user-first-last-name') === 1) {
            $rules['firstname'] = 'required|max:255';
            $rules['name']      = 'required|max:255';
        }

        $request->validate($rules);

        $finalEmail = $email ?: $request->input('email');

        // A verified email of the provider could belong to an account created in the meantime
        if ($email && Registration::emailInUse($email)) {
            DebugLog::log('registration refused: the email address belongs to an account created in the meantime.', $oidcProvider, ['email' => $email]);

            $request->session()->forget('plugin-oidc.pending');

            return redirect()->route('login')->with('message-danger', trans('oidc::ui.message.email_exists'));
        }

        // The subject must not be linked in the meantime (second tab)
        if (OidcIdentity::where('oidc_provider_id', $oidcProvider->id)->where('subject', $pending['subject'])->exists()) {
            DebugLog::log('registration refused: the provider account was linked in the meantime.', $oidcProvider, ['subject' => $pending['subject']]);

            $request->session()->forget('plugin-oidc.pending');

            return redirect()->route('login')->with('message-danger', trans('oidc::ui.message.invalid_flow'));
        }

        // Trusted providers (e.g. an own Keycloak) can skip the approval by an admin
        $autoApprove = $oidcProvider->auto_approve;

        $userDataArray = [
            'active'   => $autoApprove ? 1 : 0,
            'email'    => $finalEmail,
            // Random password: The user can set a real one with "forgot password"
            'password' => bcrypt(Str::random(40)),
            // nickname/name are not nullable - fall back to something, when the field is not collected
            'nickname' => ($pending['nickname'] ?? null) ?: ($pending['name'] ?: explode('@', $finalEmail)[0]),
            'name'     => '',
        ];

        if (config('xtipp.user-nickname') === 1) {
            $userDataArray['nickname'] = $request->input('nickname');
        }

        if (config('xtipp.user-first-last-name') === 1) {
            $userDataArray['firstname'] = $request->input('firstname');
            $userDataArray['name']      = $request->input('name');
        }

        // Same defaults as the registration of xTIPP, the general settings are strings in the config
        if (config('xtipp.email-reminder.enable-by-default') === '1') {
            $userDataArray['email_reminder'] = 1;
        }

        if (config('xtipp.email-tip-confirmation.enable-by-default') === '1') {
            $userDataArray['email_tip_confirmation'] = 1;
        }

        if (config('xtipp.email-message-notification.enable-by-default') === '1') {
            $userDataArray['email_message_notification'] = 1;
        }

        // The email with the ranking must be available for the users and enabled by default
        if (config('xtipp.ranking-mail.enable') === '1' && config('xtipp.ranking-mail.enable-by-default') === '1') {
            $userDataArray['email_ranking'] = 1;
        }

        $user = DB::transaction(function () use ($userDataArray, $oidcProvider, $pending) {
            $user = new User($userDataArray);
            $user->save();

            $availableLeagues = config('xtipp.available-leagues');
            if (!is_null($availableLeagues)) {
                $leagueParts = explode(',', $availableLeagues);
                if (count($leagueParts) === 1) {
                    $user->current_league_id = $leagueParts[0];
                    $user->save();
                }
            }

            OidcIdentity::create([
                'user_id'          => $user->id,
                'oidc_provider_id' => $oidcProvider->id,
                'subject'          => $pending['subject'],
                'email'            => $pending['email'],
                'last_login_at'    => now(),
            ]);

            return $user;
        });

        $request->session()->forget('plugin-oidc.pending');

        if ($autoApprove) {
            DebugLog::log('registration completed, the account was approved automatically.', $oidcProvider, ['user_id' => $user->id]);

            // No notification of the admins, there is nothing to approve
            $this->sendMail($user, new WelcomeActiveMail($user));

            // The provider has just verified the user, a second round trip is not needed
            Auth::guard('web')->login($user);
            $request->session()->regenerate();

            return redirect('/home')->with('message-success', trans('oidc::ui.message.registered_active'));
        }

        DebugLog::log('registration completed, the account waits for the activation by an admin.', $oidcProvider, ['user_id' => $user->id]);

        $this->sendMail($user, new WelcomeMail($user));

        $allAdmins = User::where('email_no_admin_notification', 0)
            ->whereHas('roles.role', function ($query) {
                $query->where('name', 'Admin');
            })
            ->where('active', '1')
            ->get();
        foreach ($allAdmins as $adminUser) {
            $this->sendMail($adminUser, new NewUserMail($user));
        }

        $request->session()->flash('message-success', trans('messages.register.success'));

        return redirect()->route('login');
    }

    /**
     * Send a mail and log a failure, like the registration of xTIPP: the account is already created and the visitor
     * can not do anything about it
     *
     * @param User     $recipient
     * @param Mailable $mail
     *
     * @return void
     */
    private function sendMail(User $recipient, Mailable $mail): void {
        try {
            Mail::to($recipient->email)->send($mail);
        } catch (Throwable $exception) {
            Log::error('Plugin OIDC - complete profile: ' . class_basename($mail) . ' to user ' . $recipient->id . ' failed: ' . $exception->getMessage());
        }
    }

    /**
     * @param Request $request
     *
     * @return RedirectResponse
     */
    private function registrationDisabled(Request $request): RedirectResponse {
        DebugLog::log('registration refused: the registration was disabled in the meantime.', null);

        $request->session()->forget('plugin-oidc.pending');

        return redirect()->route('login')->with('message-danger', trans('oidc::ui.message.registration_disabled'));
    }
}
