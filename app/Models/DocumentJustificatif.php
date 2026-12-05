<?php

namespace App\Models;

use App\Models\Concerns\BelongsToEntreprise;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable(['entreprise_id', 'user_id', 'id_depot', 'nom', 'type_mime', 'taille_octets', 'sha256', 'chemin', 'conserver_jusqu_au'])]
class DocumentJustificatif extends Model
{
    use BelongsToEntreprise;
    use SoftDeletes;

    protected $table = 'documents_justificatifs';

    protected $hidden = ['chemin', 'entite_liee_type', 'id_depot', 'lien_actif', 'deleted_at'];

    public function entiteLiee(): MorphTo
    {
        return $this->morphTo();
    }

    protected function casts(): array
    {
        return ['taille_octets' => 'integer', 'conserver_jusqu_au' => 'immutable_date:Y-m-d'];
    }
}
