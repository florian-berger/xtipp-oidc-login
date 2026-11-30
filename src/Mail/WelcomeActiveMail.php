<?php
namespace FlorianBerger\Oidc\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/**
 * Welcome mail for an account that is approved automatically: like the WelcomeMail of xTIPP, but without the hint
 * that an admin still has to approve the account
 */
class WelcomeActiveMail extends Mailable {
    use Queueable, SerializesModels;

    /**
     * @param User $user
     */
    public function __construct(public User $user) {
        $this->subject = trans('mails/welcome_register.subject', ['tippspiel-name' => config('app.name')]);
    }

    /**
     * Build the message
     *
     * @return WelcomeActiveMail
     */
    public function build(): WelcomeActiveMail {
        return $this->view('oidc::mails.welcome-active');
    }
}
