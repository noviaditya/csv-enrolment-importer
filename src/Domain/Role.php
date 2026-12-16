<?php

declare(strict_types=1);

namespace EnrolmentSync\Domain;

enum Role: string
{
    case Student = 'student';
    case Teacher = 'teacher';
    case Assistant = 'assistant';
}
