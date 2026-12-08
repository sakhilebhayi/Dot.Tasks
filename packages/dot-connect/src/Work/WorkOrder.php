<?php

namespace Dot\Connect\Work;

/**
 * One piece of work InfoDot asks a platform to make (contract 0.4). The source names where it came from in InfoDot
 * (`infodot:process-step:<uuid>`), and is what makes asking twice safe. People are named by their InfoDot uuid.
 */
final class WorkOrder
{
    /** @param  list<string>  $checklist */
    public function __construct(
        public readonly string $source,
        public readonly string $companyUuid,
        public readonly string $requestedBy,
        public readonly string $title,
        public readonly ?string $instructions,
        public readonly ?string $assigneeUuid,
        public readonly ?string $dueOn,
        public readonly array $checklist,
        public readonly ?string $link,
        public readonly ?string $context,
    ) {}

    /** The pattern every source follows. */
    public const SOURCE_PATTERN = '/^infodot:[a-z-]{1,40}:[A-Za-z0-9-]{1,64}$/';
}
