<?php

namespace App\Services\Imports;

use App\Models\{ImportBatch, User};

final class ReadHoneyBookProjectDiff
{
    public function execute(User $actor, int $batchId, int $rowId, bool $allowDrift = false): array
    {
        $actor = ImportInput::actor($actor);
        return ImportPersistence::transaction(function () use ($actor, $batchId, $rowId, $allowDrift) {
            User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
            ImportInput::actor($actor);
            ImportInput::lock();
            $batch = ImportBatch::whereKey($batchId)->lockForUpdate()->firstOrFail();
            return app(HoneyBookResyncReview::class)->context($batch, $rowId, $allowDrift)['view'];
        });
    }
}
