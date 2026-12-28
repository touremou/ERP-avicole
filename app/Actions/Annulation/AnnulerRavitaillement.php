<?php

namespace App\Actions\Annulation;

use App\Models\WaterReading;
use App\Models\WaterSource;
use Illuminate\Support\Facades\DB;

/** Remplissage de citerne saisi à tort : son eau et son coût sont retirés. */
class AnnulerRavitaillement
{
    /** @return bool la citerne contenait-elle encore tout ce volume ? */
    public function execute(WaterReading $releve, string $motif): bool
    {
        return DB::transaction(function () use ($releve, $motif) {
            $ligne = WaterReading::verrouillerPourAnnuler($releve->id);
            if (! $ligne->is_refill) {
                throw new \DomainException(__('Ce relevé n’est pas un ravitaillement.'));
            }

            $complet = true;
            $source  = WaterSource::withTrashed()->lockForUpdate()->find($ligne->water_source_id);
            if ($source && $source->type === 'citerne' && (float) $source->capacity_liters > 0) {
                $niveau  = (float) $source->current_level_liters - (float) $ligne->volume_added_liters;
                $complet = $niveau >= -0.01;
                $niveau  = max(0, $niveau);
                $source->update([
                    'current_level_liters'  => $niveau,
                    'current_level_percent' => min(100, $niveau / (float) $source->capacity_liters * 100),
                ]);
            }

            $ligne->marquerAnnule($motif);

            return $complet;
        });
    }
}
