<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

interface SendableResponse
{
    public function send(): void;
}
