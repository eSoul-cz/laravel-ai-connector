<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Registration;

use RuntimeException;

/**
 * A client metadata document could not be fetched: the host is down, unreachable or answers with a server error. It says
 * nothing about the document, unlike a document that was fetched and refused, so a client already stored may keep using its
 * stored data meanwhile.
 */
final class MetadataUnavailable extends RuntimeException
{
}
