<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;

class GoogleAuthController extends Controller
{
    public function redirect(Request $request)
    {
        $referralCode = $request->has('referral_code')
            ? strtoupper($request->query('referral_code'))
            : '';

        $isMobile = $request->query('mobile') === '1';

        // On encode referral_code ET l'indicateur mobile dans "state"
        // au lieu de la session, pour survivre au flux cross-domain redirect -> Google -> callback
        $statePayload = json_encode([
            'referral' => $referralCode,
            'mobile' => $isMobile,
        ]);
        $state = base64_encode($statePayload);

        return Socialite::driver('google')
            ->stateless()
            ->with(['state' => $state])
            ->redirect();
    }

    public function callback(Request $request)
    {
        $frontendUrl = env('FRONTEND_URL', 'https://studmo.com');

        try {
            $googleUser = Socialite::driver('google')->stateless()->user();
        } catch (\Exception $e) {
            return redirect($frontendUrl . '/auth/callback?error=google_failed');
        }

        // Décodage du state : referral_code + indicateur mobile
        $referralCode = null;
        $isMobile = false;
        if ($request->has('state')) {
            $decoded = json_decode(base64_decode($request->query('state')), true);
            if (is_array($decoded)) {
                $referralCode = $decoded['referral'] ?? null;
                $isMobile = $decoded['mobile'] ?? false;
            }
        }

        $user = User::where('email', $googleUser->getEmail())->first();

        if ($user) {
            $user->last_active = now();
            if (!$user->profile_pic && $googleUser->getAvatar()) {
                $user->profile_pic = $googleUser->getAvatar();
            }
            if (!$user->hasVerifiedEmail()) {
                $user->markEmailAsVerified();
            }
            $user->save();
        } else {
            $referrer = null;
            if ($referralCode) {
                $referrer = User::where('referral_code', $referralCode)->first();
            }

            $user = User::create([
                'name' => $googleUser->getName() ?? $googleUser->getNickname() ?? 'Utilisateur',
                'username' => $googleUser->getName() ?? ('user' . Str::random(6)),
                'email' => $googleUser->getEmail(),
                'password' => Hash::make(Str::random(32)),
                'profile_pic' => $googleUser->getAvatar(),
                'last_active' => now(),
                'referred_by' => $referrer?->id,
            ]);

            $user->markEmailAsVerified();

            if ($referrer && !$user->referral_credited) {
                $referrer->increment('referral_count');
                $user->referral_credited = true;
                $user->save();
            }

            $user->profile()->create([
                'niveau' => 'debutant',
                'score_moyen' => 0,
                'total_qcm' => 0,
                'points_faibles' => json_encode([]),
                'points_forts' => json_encode([]),
            ]);
        }

        $token = $user->createToken('talib_token')->plainTextToken;

        // 🔥 Redirection différente selon mobile ou web
        if ($isMobile) {
            return redirect('studmo://auth/callback?token=' . $token);
        }

        return redirect($frontendUrl . '/auth/callback?token=' . $token);
    }
}