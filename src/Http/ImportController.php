<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use EnrolmentSync\Import\ImportRunNotFound;
use EnrolmentSync\Import\PreviewApplier;
use EnrolmentSync\Persistence\ImportRunReader;

/**
 * Thin adapter for apply and past-run lookup (API-03, API-05). No rules, no SQL:
 * the applier and reader do the work and the controller shapes the response.
 */
final class ImportController
{
    public function __construct(
        private readonly PreviewApplier $applier,
        private readonly ImportRunReader $runs,
    ) {
    }

    public function apply(string $id): Response
    {
        return Response::json(200, $this->applier->apply($id));
    }

    public function show(string $id): Response
    {
        $run = $this->runs->find($id);
        if ($run === null) {
            throw ImportRunNotFound::because();
        }

        return Response::json(200, $run);
    }
}
