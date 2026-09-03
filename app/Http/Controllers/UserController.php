<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Auth\Notifications\ResetPassword;

class UserController extends Controller
{
    // Le gestionnaire/superviseur ajoute un nouvel employé
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|unique:users,email',
            'telephone_whatsapp' => 'required|regex:/^\+?[0-9]{8,15}$/',
            'poste_id' => 'required|exists:postes,id',
            'entreprise_id' => 'required|exists:entreprises,id',
        ]);

        $user = User::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'telephone_whatsapp' => $validated['telephone_whatsapp'],
            'poste_id' => $validated['poste_id'],
            'entreprise_id' => $validated['entreprise_id'],
            'password' => Hash::make(Str::random(40)), // mot de passe temporaire inutilisable
        ]);

        // Envoie le lien de définition de mot de passe (même mécanisme que "mot de passe oublié")
        Password::sendResetLink(['email' => $user->email]);

        return response()->json([
            'message' => 'Employé créé. Un email a été envoyé pour définir son mot de passe.',
            'user' => $user,
        ], 201);
    }
    public function index(Request $request)
    {
        $users = User::with(['entreprise', 'poste'])
            ->when(
                $request->entreprise_id,
                fn($query) =>
                $query->where('entreprise_id', $request->entreprise_id)
            )
            ->latest()
            ->get();

        return response()->json([
            'users' => $users,
        ]);
    }
        public function update(Request $request, User $user)
    {
        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'email' => 'sometimes|required|email|unique:users,email,' . $user->id,
            'telephone_whatsapp' => 'sometimes|required|regex:/^\+?[0-9]{8,15}$/',
            'poste_id' => 'sometimes|required|exists:postes,id',
            'entreprise_id' => 'sometimes|required|exists:entreprises,id',
        ]);

        $user->update($validated);

        return response()->json([
            'message' => 'Employé modifié avec succès.',
            'user' => $user->fresh('poste', 'entreprise'),
        ]);
    }

    // Supprimer un employé
    public function destroy(Request $request, User $user)
    {
        if ($user->id === $request->user()->id) {
            return response()->json([
                'message' => 'Vous ne pouvez pas supprimer votre propre compte.',
            ], 422);
        }

        // Empêche de supprimer un employé qui a des demandes en cours (intégrité des données)
        $ademandesActives = $user->demandes()
            ->whereIn('statut', ['en_attente', 'acceptee', 'preuve_envoyee'])
            ->exists();

        if ($ademandesActives) {
            return response()->json([
                'message' => 'Impossible de supprimer cet employé : il a des demandes actives non clôturées.',
            ], 422);
        }

        $user->delete();

        return response()->json(['message' => 'Employé supprimé avec succès.']);
    }
}
