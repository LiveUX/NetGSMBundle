<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Enum;

/**
 * Placeholder data types declared on Netgsm SMS templates (`GET /templates`).
 */
enum TemplateParameterType: string
{
    case BIGINT = 'BIGINT';
    case FLOAT = 'FLOAT';
    case TEXT = 'TEXT';
    case DATE = 'DATE';
    case DATETIME = 'DATETIME';
}
