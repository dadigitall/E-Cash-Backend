<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Demande;
use App\Models\Depense;
use App\Models\Caisse;
use App\Models\Entreprise;
use App\Models\User;
use App\Notifications\NouvelleDemandeNotification;
use App\Notifications\DemandeValideeNotification;
use App\Notifications\DemandeRejeteeNotification;
use App\Notifications\PreuveSoumiseNotification;
use App\Services\WhatsappService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class DemandeController extends Controller
{
    // Le demandeur crée une nouvelle demande
    public function store(Request $request, WhatsappService $whatsapp)
    {
        $validated = $request->validate([
            'motif' => 'required|string|max:255',
            'montant_estime' => 'required|numeric|min:1',
            'entreprise_id' => 'nullable|integer|exists:entreprises,id',
        ]);

        // Le gestionnaire tient les caisses des deux entreprises : il choisit laquelle.
        // Un employé reste toujours sur la sienne.
        $estGestionnaire = $request->user()->role === 'gestionnaire';
        $entrepriseId = $estGestionnaire
            ? ($validated['entreprise_id'] ?? $request->user()->entreprise_id)
            : $request->user()->entreprise_id;

        // Une demande en cours par personne ; par entreprise pour le gestionnaire
        $demandeActive = Demande::where('user_id', $request->user()->id)
            ->whereIn('statut', Demande::STATUTS_ACTIFS)
            ->when($estGestionnaire, fn($q) => $q->where('entreprise_id', $entrepriseId))
            ->exists();

        if ($demandeActive) {
            return response()->json([
                'message' => $estGestionnaire
                    ? 'Vous avez déjà une demande en cours pour cette entreprise. Terminez-la avant d\'en créer une autre.'
                    : 'Vous avez déjà une demande active. Terminez-la avant d\'en créer une nouvelle.',
            ], 422);
        }

        $demande = Demande::create([
            'user_id' => $request->user()->id,
            'entreprise_id' => $entrepriseId,
            'motif' => $validated['motif'],
            'montant_estime' => $validated['montant_estime'],
            'statut' => 'en_attente',
        ]);

        // Un e-mail qui échoue ne doit pas faire croire que la demande n'est pas enregistrée
        foreach (User::gestionnairesAPrevenir($demande->entreprise_id, $request->user()->id) as $gestionnaire) {
            rescue(fn() => $gestionnaire->notify(new NouvelleDemandeNotification($demande)));

            if ($gestionnaire->telephone_whatsapp) {
                $whatsapp->envoyer(
                    $gestionnaire->telephone_whatsapp,
                    'Nouvelle demande de ' . $demande->user->name . ' : ' . $demande->motif .
                        ' (' . number_format($demande->montant_estime, 0, ',', ' ') . ' FCFA)'
                );
            }
        }

        return response()->json($demande, 201);
    }

    // Le demandeur consulte l'historique de ses propres demandes
    public function mesDemandes(Request $request)
    {
        $demandes = Demande::with(Demande::RELATIONS_SUIVI)
            ->where('user_id', $request->user()->id)
            ->latest()
            ->paginate(10); // 10 demandes par page

        $enCours = Demande::where('user_id', $request->user()->id)
            ->whereIn('statut', Demande::STATUTS_ACTIFS)
            ->pluck('entreprise_id');

        // Calculé ici : les demandes en cours ne sont pas forcément sur la page affichée
        return response()->json($demandes->toArray() + [
            'en_cours' => $enCours->count(),
            'entreprises_en_cours' => $enCours->unique()->values(),
            'peut_creer' => $request->user()->role === 'gestionnaire'
                ? Entreprise::whereNotIn('id', $enCours)->exists()
                : $enCours->isEmpty(),
        ]);
    }
    // Le gestionnaire liste les demandes à traiter
    public function enAttente()
    {
        // « preuve_rejetee » reste visible : on attend un nouvel envoi, ou on clôture sans justificatif
        $demandes = Demande::with('user', 'entreprise', 'preuve')
            ->whereIn('statut', ['en_attente', 'acceptee', 'preuve_rejetee'])
            ->latest()
            ->paginate(20); // Pagination pour éviter de surcharger la réponse

        return response()->json($demandes);
    }
    public function historique(Request $request)
    {
        $filtres = $request->validate([
            'statut' => 'nullable|string|max:30',
            'entreprise_id' => 'nullable|integer',
            'recherche' => 'nullable|string|max:100',
        ]);

        $demandes = Demande::with(Demande::RELATIONS_SUIVI)
            ->when($filtres['statut'] ?? null, fn($q, $statut) => $q->where('statut', $statut))
            ->when($filtres['entreprise_id'] ?? null, fn($q, $id) => $q->where('entreprise_id', $id))
            ->when($filtres['recherche'] ?? null, fn($q, $mot) => $q->where(
                fn($w) => $w->where('motif', 'like', "%{$mot}%")
                    ->orWhereHas('user', fn($u) => $u->where('name', 'like', "%{$mot}%"))
            ))
            ->latest()
            ->paginate(10);

        return response()->json($demandes);
    }

    // Le gestionnaire accepte : débloque l'argent (mission pas encore terminée)

    public function accepter(Request $request, Demande $demande, WhatsappService $whatsapp)
    {
        if ($demande->statut !== 'en_attente') {
            return response()->json(['message' => 'Cette demande a déjà été traitée.'], 422);
        }

        $validated = $request->validate([
            'caisse_id' => 'required|exists:caisses,id',
        ]);

        $caisse = Caisse::findOrFail($validated['caisse_id']);

        if ($caisse->entreprise_id !== $demande->entreprise_id) {
            return response()->json([
                'message' => 'Cette caisse n\'appartient pas à l\'entreprise du demandeur.',
            ], 422);
        }

        if ($caisse->solde < $demande->montant_estime) {
            return response()->json([
                'message' => 'Solde insuffisant dans cette caisse. Un emprunt inter-caisses est nécessaire avant d\'accepter.',
                'solde_disponible' => $caisse->solde,
            ], 422);
        }

        DB::transaction(function () use ($demande, $caisse, $request) {
            $demande->update(['statut' => 'acceptee']);

            Depense::create([
                'demande_id' => $demande->id,
                'caisse_id' => $caisse->id,
                'montant_reel' => $demande->montant_estime,
                'enregistre_par' => $request->user()->id,
            ]);

            $caisse->decrement('solde', $demande->montant_estime);
        });

        rescue(fn() => $demande->user->notify(new DemandeValideeNotification($demande)));

        if ($demande->user->telephone_whatsapp) {
            $whatsapp->envoyer(
                $demande->user->telephone_whatsapp,
                'Votre demande "' . $demande->motif . '" a été acceptée. Vous pouvez retirer les fonds.'
            );
        }

        return response()->json([
            'message' => 'Demande acceptée.',
            'demande' => $demande->fresh('depense'),
        ]);
    }
    public function validerSansPreuve(Request $request, Demande $demande, WhatsappService $whatsapp)
    {
        if (!in_array($demande->statut, ['acceptee', 'preuve_rejetee'])) {
            return response()->json([
                'message' => 'Cette demande doit d\'abord être acceptée avant de pouvoir être clôturée sans preuve.',
            ], 422);
        }

        $validated = $request->validate([
            'commentaire_validation' => 'required|string|max:1000',
        ]);

        $demande->update([
            'statut' => 'terminee',
            'commentaire_validation' => $validated['commentaire_validation'],
            'decide_par' => $request->user()->id,
            'decide_at' => now(),
        ]);

        if ($demande->user->telephone_whatsapp) {
            $whatsapp->envoyer(
                $demande->user->telephone_whatsapp,
                'Votre demande "' . $demande->motif . '" a été clôturée sans justificatif (validation exceptionnelle).'
            );
        }

        return response()->json([
            'message' => 'Demande validée sans preuve.',
            'demande' => $demande->fresh('depense'),
        ]);
    }

    public function rejeter(Request $request, Demande $demande, WhatsappService $whatsapp)
    {
        if ($demande->statut !== 'en_attente') {
            return response()->json(['message' => 'Cette demande a déjà été traitée.'], 422);
        }

        $validated = $request->validate(['commentaire_validation' => 'nullable|string|max:1000']);

        $demande->update([
            'statut' => 'rejetee',
            'commentaire_validation' => $validated['commentaire_validation'] ?? null,
            'decide_par' => $request->user()->id,
            'decide_at' => now(),
        ]);

        rescue(fn() => $demande->user->notify(new DemandeRejeteeNotification($demande)));

        if ($demande->user->telephone_whatsapp) {
            $whatsapp->envoyer(
                $demande->user->telephone_whatsapp,
                'Votre demande "' . $demande->motif . '" a été rejetée. Vous pouvez soumettre une nouvelle demande.'
            );
        }

        return response()->json(['message' => 'Demande rejetée.', 'demande' => $demande]);
    }


    // Le demandeur soumet la preuve après achat (ou la renvoie après un refus)
    public function soumettrePreuve(Request $request, Demande $demande, WhatsappService $whatsapp)
    {
        if ($demande->user_id !== (int) $request->user()->id) {
            return response()->json(['message' => 'Accès non autorisé.'], 403);
        }

        $statutsOuverts = ['acceptee', 'preuve_rejetee'];

        if (!in_array($demande->statut, $statutsOuverts)) {
            return response()->json(['message' => 'Cette demande ne peut pas encore recevoir de preuve.'], 422);
        }

        $validated = $request->validate([
            'montant_reel' => 'required|numeric|min:0',
            'preuve' => 'required|mimes:jpg,jpeg,png,pdf|max:5120',
        ]);

        $chemin = $request->file('preuve')->store('preuves', 'public');

        if (!$chemin) {
            return response()->json([
                'message' => 'Le serveur n\'a pas pu enregistrer le fichier. Prévenez l\'administrateur (droits du dossier storage).',
            ], 500);
        }

        $enregistre = DB::transaction(function () use ($demande, $validated, $chemin, $request, $statutsOuverts) {
            // Statut revérifié ici : un double clic ne crée pas deux justificatifs
            $change = Demande::whereKey($demande->id)
                ->whereIn('statut', $statutsOuverts)
                ->update(['statut' => 'preuve_envoyee']);

            if (!$change) {
                return false;
            }

            // Un enregistrement par envoi : les justificatifs refusés restent dans l'historique
            $demande->preuves()->create([
                'chemin_fichier' => $chemin,
                'montant_declare' => $validated['montant_reel'],
                'soumis_par' => $request->user()->id,
                'soumis_at' => now(),
                'statut' => 'en_attente_verification',
            ]);

            return true;
        });

        if (!$enregistre) {
            Storage::disk('public')->delete($chemin);

            return response()->json(['message' => 'Ce justificatif a déjà été envoyé.'], 422);
        }

        foreach (User::gestionnairesAPrevenir($demande->entreprise_id, $request->user()->id) as $gestionnaire) {
            rescue(fn() => $gestionnaire->notify(new PreuveSoumiseNotification($demande->fresh())));

            if ($gestionnaire->telephone_whatsapp) {
                $whatsapp->envoyer(
                    $gestionnaire->telephone_whatsapp,
                    $demande->user->name . ' a envoyé un justificatif pour « ' . $demande->motif . ' ».'
                );
            }
        }

        return response()->json([
            'message' => 'Preuve soumise avec succès.',
            'demande' => $demande->fresh('preuve'),
        ]);
    }
}
