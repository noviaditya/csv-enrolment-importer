<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Csv\CsvReader;
use EnrolmentSync\Validate\RowValidator;

final class FileAnalyser
{
    public function analyse(CsvReader $reader, RowValidator $validator): FileAnalysis
    {
        $analysis = new FileAnalysis();

        foreach ($reader->rows() as $csvRow) {
            $result = $validator->validate($csvRow);
            if ($result->isValid() && $result->row !== null) {
                $analysis->record($result->row);
            }
        }

        return $analysis;
    }
}
