<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;


class Preuve_depense extends Model
{
    protected $table = 'preuves_depenses';
    protected $fillable = [
        'demande_id',
        'chemin_fichier',
        'montant_declare',
        'soumis_par',
        'soumis_at',
        'statut',
        'verifie_par',
        'verifie_at',
        'commentaire',
    ];

    protected $casts = [
        'soumis_at' => 'datetime',
        'verifie_at' => 'datetime',
    ];

    public function demande()
    {
        return $this->belongsTo(Demande::class);
    }

    public function soumisPar()
    {
        return $this->belongsTo(User::class, 'soumis_par')->withTrashed();
    }

    public function verifiePar()
    {
        return $this->belongsTo(User::class, 'verifie_par')->withTrashed();
    }
}
