<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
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

    public function preuve(): HasOne
    {
        return $this->hasOne(Preuve_depense::class);
    }
}
