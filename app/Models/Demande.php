<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Demande extends Model
{
    protected $table = 'demandes';

    // Tant qu'une demande est dans un de ces statuts, l'argent n'est pas justifié
    public const STATUTS_ACTIFS = ['en_attente', 'acceptee', 'preuve_envoyee', 'preuve_rejetee'];

    protected $fillable = [
        'user_id',
        'entreprise_id',
        'motif',
        'montant_estime',
        'statut',
        'commentaire_validation',
        'decide_par',
        'decide_at',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'entreprise_id' => 'integer',
        'decide_at' => 'datetime',
    ];

    // Tout ce qu'il faut pour raconter la vie d'une demande (historique)
    public const RELATIONS_SUIVI = [
        'user',
        'entreprise',
        'depense.caisse',
        'depense.enregistrePar:id,name',
        'preuve',
        'preuves.verifiePar:id,name',
        'decidePar:id,name',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function entreprise(): BelongsTo
    {
        return $this->belongsTo(Entreprise::class);
    }

    public function depense(): HasOne
    {
        return $this->hasOne(Depense::class);
    }

    // Le dernier justificatif envoyé
    public function preuve(): HasOne
    {
        return $this->hasOne(Preuve_depense::class)->latestOfMany();
    }

    // Tous les envois, refusés compris
    public function preuves(): HasMany
    {
        return $this->hasMany(Preuve_depense::class)->orderBy('id');
    }

    // Auteur du refus ou de la clôture sans justificatif
    public function decidePar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decide_par')->withTrashed();
    }
}
