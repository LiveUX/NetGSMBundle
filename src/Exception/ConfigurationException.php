<?php

declare(strict_types=1);

namespace LiveUX\NetgsmBundle\Exception;

/**
 * Thrown when bundle configuration, account credentials, or required defaults (such as sender header) are invalid or missing.
 */
final class ConfigurationException extends NetgsmException
{
}
