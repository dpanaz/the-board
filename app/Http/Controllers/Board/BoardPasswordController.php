<?php
namespace App\Http\Controllers\Board;

use App\Http\Controllers\Controller;
use App\Models\BoardMember;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Illuminate\Auth\Events\PasswordReset;

class BoardPasswordController extends Controller
{
    public function send(Request $request)
    {
        $data = $request->validate(['email' => ['required','email','max:255']]);
        $email = Str::lower(trim($data['email']));
        $broker = Password::broker('board_members');
        $broker->sendResetLink(['email'=>$email,'status'=>'active'], function (BoardMember $member, string $token) {
            $member->notify(new BoardPasswordResetNotification($token));
        });
        return back()->with('status','If an active account matches that email, a password reset link will be sent.');
    }

    public function form(Request $request, string $token)
    {
        return response()->view('board.password-reset',['token'=>$token,'email'=>$request->query('email','')])
            ->header('Referrer-Policy','no-referrer')->header('Cache-Control','no-store');
    }

    public function reset(Request $request)
    {
        $data = $request->validate([
            'email'=>['required','email','max:255'],
            'token'=>['required','string','max:255'],
            'password'=>['required','string','min:12','max:72','confirmed'],
        ]);
        $data['email'] = Str::lower(trim($data['email']));
        $data['status'] = 'active';
        $result = DB::transaction(function () use ($data) {
            DB::table('board_password_reset_tokens')->where('email',$data['email'])->lockForUpdate()->first();
            return Password::broker('board_members')->reset($data, function (BoardMember $member, string $password) {
                $member->forceFill(['password'=>$password,'remember_token'=>Str::random(60)])->save();
                event(new PasswordReset($member));
            });
        });
        if ($result !== Password::PASSWORD_RESET) {
            return back()->withErrors(['email'=>'This reset link is invalid or expired. Request a new link.'])->withInput($request->only('email'));
        }
        return redirect()->route('board.login')->with('status','Password updated. Sign in with your new password.');
    }
}

class BoardPasswordResetNotification extends Notification
{
    public function __construct(public string $token) {}
    public function via(object $notifiable): array { return ['mail']; }
    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject('Reset your NBTX Club password')
            ->line('A password reset was requested for your NBTX Club account.')
            ->action('Reset password', route('board.password.reset',['token'=>$this->token,'email'=>$notifiable->email]))
            ->line('This link expires in 60 minutes. If you did not request it, ignore this email.');
    }
}
