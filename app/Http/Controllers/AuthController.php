<?php

namespace App\Http\Controllers;

use App\Models\Poste;
use App\Models\User;
use App\Notifications\ReinitialisationMotDePasseNotification;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function register(Request $request)
    {
        // Id du poste « Autre » (null si le seeder n'a pas encore été lancé)
        $posteAutreId = Poste::where('slug', Poste::SLUG_AUTRE)->value('id');

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|unique:users,email',
            'password' => 'required|min:6|confirmed',
            'telephone_whatsapp' => ['required', 'regex:/^\+?[0-9]{8,15}$/'],
            'poste_id' => 'required|exists:postes,id',
            'poste_autre' => [
                Rule::requiredIf(fn () => $posteAutreId && (int) $request->poste_id === (int) $posteAutreId),
                'nullable',
                'string',
                'max:100',
            ],
            'entreprise_id' => 'required|exists:entreprises,id',
        ], [
            'poste_autre.required' => 'Veuillez préciser votre poste.',
        ]);

        $poste = Poste::findOrFail($validated['poste_id']);

        $user = User::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
            'telephone_whatsapp' => $validated['telephone_whatsapp'],
            'poste_id' => $poste->id,
            // La précision n'est enregistrée que pour le poste « Autre »
            'poste_autre' => $poste->estAutre() ? trim($validated['poste_autre']) : null,
            'entreprise_id' => $validated['entreprise_id'],
        ]);

        $user->load('poste', 'entreprise');

        return response()->json([
            'user' => $user,
            'role' => $user->role, // toujours issu de poste->role (« Autre » = demandeur)
            'entreprise' => $user->entreprise?->slug,
            'token' => $user->createToken('auth_token')->plainTextToken,
        ], 201);
    }

    public function login(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
            'password' => 'required',
        ]);

        $user = User::where('email', $request->email)->first();

        if (!$user || !Hash::check($request->password, $user->password)) {
            throw ValidationException::withMessages([
                'email' => ['Identifiants incorrects.'],
            ]);
        }

        $user->load('poste', 'entreprise');

        return response()->json([
            'user' => $user,
            'role' => $user->role,
            'entreprise' => $user->entreprise?->slug,
            'token' => $user->createToken('auth_token')->plainTextToken,
        ]);
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Déconnecté']);
    }

    public function me(Request $request)
    {
        $user = $request->user()->load('poste', 'entreprise');

        return response()->json([
            'user' => $user,
            'role' => $user->role,
        ]);
    }

    public function motDePasseOublie(Request $request)
    {
        $request->validate(['email' => 'required|email']);

        $statut = Password::sendResetLink($request->only('email'), function (User $user, string $token) {
            $user->notify(new ReinitialisationMotDePasseNotification($token, reinitialisation: true));
        });

        return $statut === Password::RESET_LINK_SENT
            ? response()->json(['message' => 'Lien de réinitialisation envoyé par email.'])
            : response()->json([
                'message' => $statut === Password::RESET_THROTTLED
                    ? 'Un lien vient déjà d\'être envoyé. Patientez une minute avant de réessayer.'
                    : 'Impossible d\'envoyer le lien.',
            ], 422);
    }

    public function reinitialiserMotDePasse(Request $request)
    {
        $validated = $request->validate([
            'token' => 'required',
            'email' => 'required|email',
            'password' => 'required|min:6|confirmed',
        ]);

        $statut = Password::reset(
            $validated,
            function ($user, $password) {
                $user->forceFill([
                    'password' => Hash::make($password),
                    'password_set_at' => now(),
                ])->save();

                event(new PasswordReset($user));
            }
        );

        return $statut === Password::PASSWORD_RESET
            ? response()->json(['message' => 'Mot de passe défini avec succès.'])
            : response()->json(['message' => 'Token invalide ou expiré.'], 422);
    }
}