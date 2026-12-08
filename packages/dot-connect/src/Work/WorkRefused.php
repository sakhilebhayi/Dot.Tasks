<?php

namespace Dot\Connect\Work;

use RuntimeException;

/**
 * The platform will not make this work. `reason` is a short code InfoDot shows in plain words: `not_allowed` (the person
 * may not create work here), `company_not_here` (the company does not use this platform), `assignee_not_in_company`.
 */
final class WorkRefused extends RuntimeException
{
    public const NOT_ALLOWED = 'not_allowed';

    public const COMPANY_NOT_HERE = 'company_not_here';

    public const ASSIGNEE_NOT_IN_COMPANY = 'assignee_not_in_company';

    public function __construct(public readonly string $reason, string $message = '')
    {
        parent::__construct($message !== '' ? $message : $reason);
    }
}
