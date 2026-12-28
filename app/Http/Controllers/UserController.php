<?php

namespace App\Http\Controllers;

use App\Models\Demande;
use App\Models\Poste;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    // Le gestionnaire/superviseur ajoute un nouvel employé
    public function store(Request $request)
    {
        $posteAutreId = Poste::where('slug', Poste::SLUG_AUTRE)->value('id');

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            // Un employé retiré peut être réembauché avec la même adresse
            'email' => ['required', 'email', Rule::unique('users', 'email')->whereNull('deleted_at')],
            'telephone_whatsapp' => 'required|regex:/^\+?[0-9]{8,15}$/',
            'poste_id' => 'required|exists:postes,id',
            'poste_autre' => [
                Rule::requiredIf(fn () => $posteAutreId && (int) $request->poste_id === (int) $posteAutreId),
                'nullable',
                'string',
                'max:100',
            ],
            'entreprise_id' => 'required|exists:entreprises,id',
        ], [
            'poste_autre.required' => 'Veuillez préciser le poste.',
        ]);

        $poste = Poste::findOrFail($validated['poste_id']);

        $donnees = [
            'name' => $validated['name'],
            'email' => $validated['email'],
            'telephone_whatsapp' => $validated['telephone_whatsapp'],
            'poste_id' => $poste->id,
            // La précision n'est enregistrée que pour le poste « Autre » (rôle : demandeur)
            'poste_autre' => $poste->estAutre() ? trim($validated['poste_autre']) : null,
            'entreprise_id' => $validated['entreprise_id'],
            'password' => Hash::make(Str::random(40)), // mot de passe temporaire inutilisable
        ];

        $user = User::onlyTrashed()->where('email', $validated['email'])->first();

        if ($user) {
            $user->restore();
            $user->forceFill([...$donnees, 'password_set_at' => null])->save();
        } else {
            $user = User::create($donnees);
        }

        // Envoie le lien de définition de mot de passe (même mécanisme que "mot de passe oublié")
        Password::sendResetLink(['email' => $user->email]);

        return response()->json([
            'message' => 'Employé créé. Un email a été envoyé pour définir son mot de passe.',
            'user' => $user->load('poste', 'entreprise'),
        ], 201);
    }

    public function index(Request $request)
    {
        $users = User::with(['entreprise', 'poste'])
            ->when(
                $request->entreprise_id,
                fn ($query) => $query->where('entreprise_id', $request->entreprise_id)
            )
            ->latest()
            ->get();

        return response()->json([
            'users' => $users,
        ]);
    }

    public function update(Request $request, User $user)
    {
        $posteAutreId = Poste::where('slug', Poste::SLUG_AUTRE)->value('id');

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'email' => 'sometimes|required|email|unique:users,email,' . $user->id,
            'telephone_whatsapp' => 'sometimes|nullable|regex:/^\+?[0-9]{8,15}$/',
            'poste_id' => 'sometimes|required|exists:postes,id',
            'poste_autre' => [
                Rule::requiredIf(fn () => $posteAutreId
                    && $request->has('poste_id')
                    && (int) $request->poste_id === (int) $posteAutreId),
                'nullable',
                'string',
                'max:100',
            ],
            'entreprise_id' => 'sometimes|required|exists:entreprises,id',
        ], [
            'poste_autre.required' => 'Veuillez préciser le poste.',
        ]);

        // Si le poste change, on recalcule la précision
        if (array_key_exists('poste_id', $validated)) {
            $poste = Poste::findOrFail($validated['poste_id']);
            $validated['poste_autre'] = $poste->estAutre()
                ? trim($validated['poste_autre'] ?? '')
                : null;
        } else {
            unset($validated['poste_autre']);
        }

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
            ->whereIn('statut', Demande::STATUTS_ACTIFS)
            ->exists();

        if ($ademandesActives) {
            return response()->json([
                'message' => 'Impossible de supprimer cet employé : il a des demandes actives non clôturées.',
            ], 422);
        }

        // Désactivation : l'historique financier de l'employé est conservé
        $user->tokens()->delete();
        $user->delete();

        return response()->json(['message' => 'Employé supprimé avec succès.']);
    }
}