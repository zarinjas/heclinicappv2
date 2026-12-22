<?php

namespace App\Services;

use App\Models\Patient;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;

final class PlatoAccountLinkService
{
    public function __construct(
        private readonly PlatoProxyService $plato,
        private readonly PlatoPatientMergeService $mergeService,
    ) {}

    public function relink(Patient $account, string $platoId, User $admin): void
    {
        if (! $this->belongsToAccount($account, $platoId)) {
            throw new InvalidArgumentException("That Plato record does not match this account's NRIC or phone.");
        }

        $conflict = Patient::withTrashed()->where('idplato', $platoId)->whereKeyNot($account->id)->first();
        if ($conflict !== null) {
            throw new InvalidArgumentException("That Plato record is already linked to account #{$conflict->id} ({$conflict->name}). Merge that account first.");
        }

        $previous = $account->idplato;
        $account->update(['idplato' => $platoId]);

        Log::info('Admin relinked app account to Plato record', [
            'patient_id' => $account->id,
            'from' => $previous,
            'to' => $platoId,
            'admin_id' => $admin->id,
        ]);
    }

    public function merge(Patient $account, string $survivorId, string $mergedId, string $acknowledge, User $admin): void
    {
        if (! $this->mergeService->enabled()) {
            throw new InvalidArgumentException('Plato merge is disabled on this server. Set PLATO_MERGE_ENABLED=true to enable it.');
        }

        if ($acknowledge !== $this->mergeService->acknowledgePhrase()) {
            throw new InvalidArgumentException('Please type the acknowledgement phrase exactly to confirm.');
        }

        if ($survivorId === $mergedId) {
            throw new InvalidArgumentException('Select two different Plato records.');
        }

        if (! $this->belongsToAccount($account, $survivorId) || ! $this->belongsToAccount($account, $mergedId)) {
            throw new InvalidArgumentException("Both records must belong to this patient's NRIC or phone.");
        }

        if (Patient::withTrashed()->where('idplato', $survivorId)->whereKeyNot($account->id)->exists()) {
            throw new InvalidArgumentException('The surviving Plato record is linked to another mobile account.');
        }

        $result = $this->mergeService->merge($survivorId, $mergedId);
        if (! empty($result['error'])) {
            throw new RuntimeException('Plato merge failed: '.($result['message'] ?? 'unknown error'));
        }

        if ($account->idplato !== $survivorId) {
            $account->update(['idplato' => $survivorId]);
        }

        Log::info('Admin merged Plato patient records', [
            'patient_id' => $account->id,
            'survivor_id' => $survivorId,
            'merged_id' => $mergedId,
            'admin_id' => $admin->id,
        ]);
    }

    public function searchQueries(Patient $account): array
    {
        $queries = [];

        if (! empty($account->nric)) {
            $queries[] = ['nric' => $account->nric];
        }
        if (! empty($account->telephone)) {
            $queries[] = ['telephone' => $account->telephone];
        }

        return $queries;
    }

    private function belongsToAccount(Patient $account, string $platoId): bool
    {
        foreach ($this->searchQueries($account) as $query) {
            $response = $this->plato->proxy('GET', 'search/patient', $query);
            if (! empty($response['error'])) {
                continue;
            }

            foreach ($response['data'] ?? [] as $row) {
                if ((string) ($row['_id'] ?? '') === $platoId) {
                    return true;
                }
            }
        }

        return false;
    }
}
