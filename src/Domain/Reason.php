<?php

declare(strict_types=1);

namespace EnrolmentSync\Domain;

enum Reason: string
{
    case Ok = 'ok';
    case MissingField = 'missing_field';
    case InvalidEmail = 'invalid_email';
    case InvalidValue = 'invalid_value';
    case BadDate = 'bad_date';
    case EndsBeforeStart = 'ends_before_start';
    case DuplicateInFile = 'duplicate_in_file';
    case StaleSource = 'stale_source';
    case RoleConflictInFile = 'role_conflict_in_file';

    /**
     * Primary-reason precedence for a row with several validation problems (D-23).
     *
     * @return list<Reason>
     */
    public static function validationOrder(): array
    {
        return [
            self::MissingField,
            self::InvalidEmail,
            self::InvalidValue,
            self::BadDate,
            self::EndsBeforeStart,
        ];
    }
}
