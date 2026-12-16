<?php

declare(strict_types=1);

namespace EnrolmentSync\Domain;

enum Status: string
{
    case Active = 'active';
    case Suspended = 'suspended';
}
