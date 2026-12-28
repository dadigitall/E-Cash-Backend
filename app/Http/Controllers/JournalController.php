<?php

namespace App\Http\Controllers;

use App\Models\Approvisionnement;
use App\Models\Caisse;
use App\Models\Demande;
use App\Models\Emprunt;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/*
 * Journal complet : tout ce qui s'est passé, du plus récent au plus ancien.
 * Il est reconstitué à partir des tables existantes, donc les anciennes données y figurent aussi.
 */
class JournalController extends Controller
{
    private const PAR_PAGE = 25;

    public function index(Request $request)
    {
        $filtres = $request->validate([
            'categorie' => 'nullable|in:demandes,argent,comptes',
            'recherche' => 'nullable|string|max:100',
            'page' => 'nullable|integer|min:1',
        ]);

        $categorie = $filtres['categorie'] ?? null;
        $evenements = collect()
            ->concat(!$categorie || $categorie === 'demandes' ? $this->demandes() : [])
            ->concat(!$categorie || $categorie === 'argent' ? $this->argent() : [])
            ->concat(!$categorie || $categorie === 'comptes' ? $this->comptes() : []);

        if ($mot = mb_strtolower(trim($filtres['recherche'] ?? ''))) {
            $evenements = $evenements->filter(fn($e) => str_contains(
                mb_strtolower($e['titre'] . ' ' . $e['detail'] . ' ' . $e['acteur']),
                $mot
            ));
        }

        $evenements = $evenements->sortBy([['date', 'desc'], ['ref', 'desc']])->values();
        $page = (int) ($filtres['page'] ?? 1);

        return response()->json([
            'data' => $evenements->forPage($page, self::PAR_PAGE)->values(),
            'current_page' => $page,
            'last_page' => max(1, (int) ceil($evenements->count() / self::PAR_PAGE)),
            'total' => $evenements->count(),
        ]);
    }

    private function evenement(string $ref, $date, string $type, string $categorie, string $titre, array $plus = []): array
    {
        return array_merge([
            'ref' => $ref,
            'date' => Carbon::parse($date)->toISOString(),
            'type' => $type,
            'categorie' => $categorie,
            'titre' => $titre,
            'detail' => '',
            'acteur' => '',
            'montant' => null,
            'preuve_id' => null,
            'demande' => null,
        ], $plus);
    }

    private function demandes(): Collection
    {
        $liste = collect();

        foreach (Demande::with(Demande::RELATIONS_SUIVI)->get() as $d) {
            $auteur = $d->user?->name ?? 'Employé';
            $sujet = ['demande' => ['motif' => $d->motif, 'montant_estime' => $d->montant_estime, 'user' => ['name' => $auteur]]];

            $liste->push($this->evenement("demande:{$d->id}", $d->created_at, 'demande_creee', 'demandes', "Nouvelle demande : {$d->motif}", [
                'acteur' => $auteur,
                'montant' => $d->montant_estime,
                'detail' => $d->entreprise?->nom ?? '',
            ]));

            if ($d->depense) {
                $liste->push($this->evenement("acceptation:{$d->id}", $d->depense->date_depense ?? $d->depense->created_at, 'demande_acceptee', 'demandes', "Demande acceptée : {$d->motif}", [
                    'acteur' => $d->depense->enregistrePar?->name ?? '',
                    'montant' => $d->montant_estime,
                    'detail' => "Demandée par {$auteur} · " . ($d->depense->caisse?->nom ?? 'caisse'),
                ]));
            }

            foreach ($d->preuves as $p) {
                $liste->push($this->evenement("envoi:{$p->id}", $p->soumis_at ?? $p->created_at, 'justificatif_envoye', 'demandes', "Justificatif envoyé : {$d->motif}", [
                    'acteur' => $auteur,
                    'montant' => $p->montant_declare,
                    'preuve_id' => $p->id,
                ] + $sujet));

                if (in_array($p->statut, ['valide', 'rejete'])) {
                    $refus = $p->statut === 'rejete';
                    $liste->push($this->evenement("verification:{$p->id}", $p->verifie_at ?? $p->updated_at, $refus ? 'justificatif_refuse' : 'justificatif_valide', 'demandes', ($refus ? 'Justificatif refusé : ' : 'Justificatif validé : ') . $d->motif, [
                        'acteur' => $p->verifiePar?->name ?? '',
                        'montant' => $p->montant_declare,
                        'detail' => $refus && $p->commentaire ? "Raison : {$p->commentaire}" : "Demandée par {$auteur}",
                        'preuve_id' => $p->id,
                    ] + $sujet));
                }
            }

            $sansJustificatif = $d->statut === 'terminee' && !$d->preuves->contains('statut', 'valide');

            if ($d->statut === 'rejetee' || $sansJustificatif) {
                $liste->push($this->evenement("decision:{$d->id}", $d->decide_at ?? $d->updated_at, $sansJustificatif ? 'cloture_sans_justificatif' : 'demande_refusee', 'demandes', ($sansJustificatif ? 'Clôturée sans justificatif : ' : 'Demande refusée : ') . $d->motif, [
                    'acteur' => $d->decidePar?->name ?? '',
                    'montant' => $d->montant_estime,
                    'detail' => $d->commentaire_validation ? "Raison : {$d->commentaire_validation}" : "Demandée par {$auteur}",
                ]));
            }
        }

        return $liste;
    }

    private function argent(): Collection
    {
        $liste = collect();

        foreach (Approvisionnement::with('caisse', 'enregistrePar')->get() as $a) {
            $liste->push($this->evenement("appro:{$a->id}", $a->date_approvisionnement ?? $a->created_at, 'approvisionnement', 'argent', 'Caisse approvisionnée : ' . ($a->caisse?->nom ?? ''), [
                'acteur' => $a->enregistrePar?->name ?? '',
                'montant' => $a->montant,
                'detail' => $a->motif ?? '',
            ]));
        }

        foreach (Emprunt::with('caissePreteuse', 'caisseEmprunteuse', 'enregistrePar')->get() as $e) {
            $trajet = ($e->caissePreteuse?->nom ?? '?') . ' → ' . ($e->caisseEmprunteuse?->nom ?? '?');

            $liste->push($this->evenement("emprunt:{$e->id}", $e->date_emprunt ?? $e->created_at, 'emprunt', 'argent', "Emprunt entre caisses : {$trajet}", [
                'acteur' => $e->enregistrePar?->name ?? '',
                'montant' => $e->montant,
                'detail' => $e->motif ?? '',
            ]));

            if ($e->date_remboursement) {
                $liste->push($this->evenement("remboursement:{$e->id}", $e->date_remboursement, 'remboursement', 'argent', "Emprunt remboursé : {$trajet}", [
                    'montant' => $e->montant,
                    'detail' => $e->motif ?? '',
                ]));
            }
        }

        foreach (Caisse::with('entreprise')->get() as $c) {
            $liste->push($this->evenement("caisse:{$c->id}", $c->created_at ?? now(), 'caisse_creee', 'argent', "Caisse créée : {$c->nom}", [
                'detail' => $c->entreprise?->nom ?? '',
            ]));
        }

        return $liste;
    }

    private function comptes(): Collection
    {
        $liste = collect();

        foreach (User::withTrashed()->with('poste', 'entreprise')->get() as $u) {
            $detail = trim(($u->poste_libelle ?? '') . ' · ' . ($u->entreprise?->nom ?? ''), ' ·');

            $liste->push($this->evenement("compte:{$u->id}", $u->created_at ?? now(), 'compte_cree', 'comptes', "Compte créé : {$u->name}", [
                'detail' => $detail,
            ]));

            if ($u->deleted_at) {
                $liste->push($this->evenement("retrait:{$u->id}", $u->deleted_at, 'compte_retire', 'comptes', "Compte retiré : {$u->name}", [
                    'detail' => $detail,
                ]));
            }
        }

        return $liste;
    }
}
