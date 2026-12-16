<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Persistence\PreviewStore;
use EnrolmentSync\Upload\UploadStorage;

/**
 * Apply orchestration (API-03): locks the preview row, returns the stored result
 * on repeat (idempotent), and otherwise calls the shared ImportService::apply
 * with expectedCounts = the stored summary's by_action so the core computes drift
 * (D-21). All counts, drift and durations come from ApplyResult, never computed here.
 */
final class PreviewApplier
{
    public function __construct(
        private readonly PreviewStore $store,
        private readonly ImportService $import,
        private readonly UploadStorage $storage,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function apply(string $id): array
    {
        $this->store->begin();

        try {
            $preview = $this->store->findForUpdate($id);
            if ($preview === null) {
                $this->store->rollBack();
                throw PreviewNotFound::because();
            }

            if ($preview['applied_run_id'] !== null) {
                $this->store->rollBack();

                return $preview['apply_result'] ?? [];
            }

            if ($preview['expired'] === true || $preview['purged_at'] !== null) {
                $this->store->rollBack();
                throw PreviewExpired::because();
            }

            try {
                $path = $this->storage->resolve($preview['file_path']);
            } catch (\RuntimeException) {
                $this->store->rollBack();
                throw PreviewExpired::because();
            }

            /** @var array<string, int> $byAction */
            $byAction = is_array($preview['summary']['by_action'] ?? null)
                ? $preview['summary']['by_action']
                : [];

            $result = $this->import->apply(
                $path,
                new ApplyOptions('http', $preview['file_name'], $byAction),
            );

            $response = [
                'run_id' => $result->runId,
                'applied' => $result->applied,
                'drift' => $result->drift,
                'duration_ms' => $result->durationMs,
            ];

            $this->store->markApplied($id, $result->runId, $response);
            $this->store->commit();

            // Return the jsonb as stored so a repeat and this first response are
            // byte-identical (jsonb reorders keys deterministically).
            $stored = $this->store->find($id);

            return ($stored !== null ? $stored['apply_result'] : null) ?? $response;
        } catch (\Throwable $e) {
            $this->store->rollBack();
            throw $e;
        }
    }
}
