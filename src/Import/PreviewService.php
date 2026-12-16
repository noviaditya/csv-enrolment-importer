<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Config\Config;
use EnrolmentSync\Domain\ImportSummary;
use EnrolmentSync\Persistence\PreviewRowSink;
use EnrolmentSync\Persistence\PreviewStore;
use EnrolmentSync\Upload\UploadStorage;

/**
 * Preview orchestration (API-01): stores the upload, runs the shared
 * ImportService::preview, persists preview_rows and the summary, and rolls
 * everything back (including the stored file) on any failure. The PreviewStore
 * must use a second Db connection, never the one ImportService holds read-only.
 */
final class PreviewService
{
    public function __construct(
        private readonly UploadStorage $storage,
        private readonly PreviewStore $store,
        private readonly ImportService $import,
        private readonly Config $config,
        private readonly ?PreviewCleaner $cleaner = null,
    ) {
    }

    /**
     * @param array<string, mixed> $fileEntry a $_FILES['file'] entry
     * @return array<string, mixed>
     */
    public function create(array $fileEntry): array
    {
        $this->cleaner?->purgeExpired();

        /** @var string $tmp */
        $tmp = is_string($fileEntry['tmp_name'] ?? null) ? $fileEntry['tmp_name'] : '';
        /** @var string $name */
        $name = is_string($fileEntry['name'] ?? null) ? $fileEntry['name'] : '';

        return $this->persist($this->storage->store($tmp, $name));
    }

    /**
     * @return array<string, mixed>
     */
    public function createFromPath(string $path, string $displayName): array
    {
        return $this->persist($this->storage->copyFrom($path, $displayName));
    }

    /**
     * @param array{id: string, path: string, name: string, size: int, sha256: string} $stored
     * @return array<string, mixed>
     */
    private function persist(array $stored): array
    {
        $id = $stored['id'];

        try {
            $this->store->begin();
            $this->store->create(
                $id,
                $stored['path'],
                $stored['sha256'],
                $stored['name'],
                $stored['size'],
                $this->config->previewTtlSeconds(),
            );

            $sink = new PreviewRowSink($this->store, $id);
            $summary = $this->import->preview($stored['path'], $sink);
            $sink->flush();

            $summaryArray = [
                'total' => $summary->total(),
                'by_action' => $summary->byAction(),
                'by_reason' => $summary->byReason(),
            ];
            $this->store->finish($id, $summaryArray);
            $this->store->commit();
        } catch (\Throwable $e) {
            $this->store->rollBack();
            $this->storage->discard($stored['path']);
            throw $e;
        }

        $preview = $this->store->find($id);

        return [
            'id' => $id,
            'file' => [
                'name' => $stored['name'],
                'size' => $stored['size'],
                'sha256' => $stored['sha256'],
            ],
            'summary' => $summaryArray,
            'expires_at' => $preview['expires_at'] ?? null,
        ];
    }
}
