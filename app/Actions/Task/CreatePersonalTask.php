<?php

namespace App\Actions\Task;

use App\Models\TaskAssignment;
use App\Models\TaskTemplate;
use App\Models\User;
use Illuminate\Validation\Rule;

/**
 * SA PROPRE TÂCHE — chacun tient sa liste, sans droit Planning.
 *
 * Le terrain le permettait à tout employé, le bureau à personne sans
 * `planning.C` : la même personne pouvait noter « réparer l'abreuvoir » au
 * téléphone et pas à l'ordinateur. Une règle, deux portes (TaskController::
 * storePersonal, SyncService `task.create`). Affecter à AUTRUI ou au
 * libre-service reste réservé au Planning.
 */
final class CreatePersonalTask
{
    /** @return array<string, mixed> Règles communes aux deux portes. */
    public static function regles(): array
    {
        return [
            'title'          => 'required|string|max:255',
            // Liste contrainte : une tâche mal catégorisée devient invisible de
            // tous les filtres.
            'category'       => ['required', Rule::in(array_keys(TaskTemplate::CATEGORIES))],
            'scheduled_date' => 'required|date',
            'priority'       => 'nullable|in:basse,normale,haute,critique',
            'description'    => 'nullable|string|max:500',
        ];
    }

    /** Il faut une fiche employé : la tâche se rattache à une personne. */
    public static function autorise(?User $auteur): bool
    {
        return $auteur?->employee !== null;
    }

    public function execute(array $donnees, User $auteur): TaskAssignment
    {
        return TaskAssignment::create([
            'uuid'              => $donnees['uuid'] ?? null,
            'title'             => $donnees['title'],
            'category'          => $donnees['category'],
            'employee_id'       => $auteur->employee->id,
            'scheduled_date'    => $donnees['scheduled_date'],
            'priority'          => $donnees['priority'] ?? 'normale',
            'description'       => $donnees['description'] ?? null,
            'status'            => 'a_faire',
            'is_auto_generated' => false,
        ]);
    }
}
