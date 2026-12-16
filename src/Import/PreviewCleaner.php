<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Persistence\PreviewStore;
use EnrolmentSync\Upload\UploadStorage;

/**
 * Bounded opportunistic purge of expired previews and their stored files
 * (API-07). The import_previews metadata row is kept so an expired id keeps
 * answering 410 and an applied preview keeps its stored result. Any failure is
 * swallowed (logged by class name only) so cleanup never breaks a request.
 */
final class PreviewCleaner
{
    public function __construct(
        private readonly PreviewStore $store,
        private readonly UploadStorage $storage,
    ) {
    }

    public function purgeExpired(int $limit = 50): int
    {
        $purged = 0;

        try {
            foreach ($this->store->claimExpired($limit) as $preview) {
                $this->store->deleteRows($preview['id']);
                $this->storage->discard($preview['file_path']);
                $purged++;
            }
        } catch (\Throwable $e) {
            error_log($e::class);
        }

        return $purged;
    }
}
